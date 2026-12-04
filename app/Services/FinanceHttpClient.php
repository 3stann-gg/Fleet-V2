<?php

namespace App\Services;

use App\Exceptions\FinanceIntegrationException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use stdClass;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

final class FinanceHttpClient
{
    private const PATH = '/api/v1/integrations/fleet/budgets';

    public const PILOT_COST_CENTER = 'FLEET-01';

    private const MAX_RESPONSE_BYTES = 1_048_576;

    public function __construct(
        private readonly FinanceHostResolver $resolver,
        private readonly Factory $http,
        private readonly FinanceRequestBudget $requestBudget,
    ) {}

    public function budgetReadEnabled(): bool
    {
        return config('services.finance.enabled') === true
            && config('services.finance.budget_read_enabled') === true;
    }

    public function budgetReadConfigured(): bool
    {
        return $this->settings() !== null;
    }

    /** @return array<array-key, mixed>|stdClass */
    public function getBudgetJson(int $fiscalYear): array|stdClass
    {
        if (! $this->budgetReadEnabled()) {
            throw new FinanceIntegrationException('disabled', 'Finance budget integration is disabled.');
        }

        $settings = $this->settings();
        if ($settings === null) {
            throw new FinanceIntegrationException('not_configured', 'Finance budget configuration is incomplete or invalid.');
        }

        if ($fiscalYear < 1000 || $fiscalYear > 9999) {
            throw new FinanceIntegrationException('invalid_year', 'Select a four-digit fiscal year.');
        }

        try {
            $addresses = $this->resolver->addresses($settings['host']);
        } catch (Throwable) {
            $addresses = [];
        }

        if ($addresses === []) {
            $this->fail('connection_failed', 'Could not connect to Finance.');
        }

        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                || IpUtils::checkIp($address, ['192.88.99.0/24', '224.0.0.0/4'])) {
                $this->fail('unsafe_destination', 'The Finance destination is invalid.');
            }
        }

        $responseTooLarge = false;
        try {
            $response = $this->http->acceptJson()
                ->withHeaders(['X-API-Key' => $settings['key']])
                ->setHandler(new CurlHandler)
                ->withOptions([
                    'verify' => true,
                    'debug' => false,
                    'proxy' => '',
                    'protocols' => ['https'],
                    'curl' => [
                        // Pin the validated DNS result while preserving hostname-based TLS verification.
                        CURLOPT_RESOLVE => [$settings['host'].':443:'.$addresses[0]],
                    ],
                ])
                ->withMiddleware(function (callable $next) use (&$responseTooLarge): callable {
                    return function (RequestInterface $request, array $options) use ($next, &$responseTooLarge): PromiseInterface {
                        $stream = Utils::streamFor();
                        $options['sink'] = FnStream::decorate($stream, [
                            'write' => static function (string $chunk) use ($stream, &$responseTooLarge): int {
                                if ($stream->tell() + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                                    $responseTooLarge = true;

                                    return 0;
                                }

                                return $stream->write($chunk);
                            },
                        ]);

                        return $next($request, $options);
                    };
                })
                ->withoutRedirecting()
                ->connectTimeout($settings['connectTimeout'])
                ->timeout($settings['timeout'])
                ->beforeSending(fn () => $this->requestBudget->reserve())
                ->retry(2, 100, static fn (?Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && in_array($exception->response->status(), [502, 503, 504], true)), throw: false)
                ->get($settings['baseUrl'].self::PATH, [
                    'cost_center_code' => $settings['costCenter'],
                    'fiscal_year' => $fiscalYear,
                ]);
        } catch (FinanceIntegrationException $failure) {
            throw $failure;
        } catch (RequestException $failure) {
            $response = $failure->response;
        } catch (Throwable) {
            if ($responseTooLarge) {
                $this->fail('invalid_response', 'Finance returned an oversized response.');
            }

            $this->fail('connection_failed', 'Could not connect to Finance.');
        }

        return $this->decode($response, $settings['key']);
    }

    /** @return array{baseUrl: string, host: string, key: string, costCenter: string, timeout: int, connectTimeout: int}|null */
    private function settings(): ?array
    {
        $baseUrl = config('services.finance.outbound.base_url');
        $key = config('services.finance.outbound.key');
        $costCenter = config('services.finance.cost_center_code');
        $timeout = $this->timeout(config('services.finance.outbound.timeout'));
        $connectTimeout = $this->timeout(config('services.finance.outbound.connect_timeout'));
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        $domain = '(?:'.$label.'\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?';

        if (! function_exists('curl_exec')
            || ! is_string($baseUrl) || preg_match('~\Ahttps://('.$domain.')(?::443)?/?\z~i', $baseUrl, $matches) !== 1
            || strlen($matches[1]) > 253
            || ! is_string($key) || preg_match('/\A[!-~]{1,256}\z/', $key) !== 1
            || $costCenter !== self::PILOT_COST_CENTER
            || $timeout === null || $connectTimeout === null || $connectTimeout > $timeout) {
            return null;
        }

        $host = strtolower($matches[1]);
        if (preg_match('/\.(?:localhost|local|internal|invalid|home\.arpa)\z/', $host) === 1) {
            return null;
        }

        return [
            'baseUrl' => 'https://'.$host,
            'host' => $host,
            'key' => $key,
            'costCenter' => $costCenter,
            'timeout' => $timeout,
            'connectTimeout' => $connectTimeout,
        ];
    }

    private function timeout(mixed $value): ?int
    {
        if (! is_int($value) && (! is_string($value) || preg_match('/\A[1-9][0-9]?\z/', $value) !== 1)) {
            return null;
        }

        $seconds = (int) $value;

        return $seconds >= 1 && $seconds <= 30 ? $seconds : null;
    }

    /** @return array<array-key, mixed>|stdClass */
    private function decode(#[SensitiveParameter] Response $response, #[SensitiveParameter] string $key): array|stdClass
    {
        if ($response->redirect()) {
            $this->fail('redirect_rejected', 'Finance redirects are blocked.');
        }

        if ($response->status() !== 200) {
            if ($response->status() === 429) {
                $this->requestBudget->recordRetryAfter($response->header('Retry-After'));
            }

            [$code, $message] = match ($response->status()) {
                401 => ['authentication_failed', 'Finance rejected the API credential.'],
                403 => ['forbidden', 'Finance denied access to the budget operation.'],
                404 => ['not_found', 'The Finance budget resource is unavailable.'],
                422 => ['request_rejected', 'Finance rejected the budget request parameters.'],
                429 => ['rate_limited', 'Finance rate-limited the budget request.'],
                default => ['unavailable', 'Finance is unavailable.'],
            };

            $this->fail($code, $message);
        }

        if (preg_match('/\Aapplication\/json(?:\s*;|\z)/i', $response->header('Content-Type')) !== 1) {
            $this->fail('invalid_response', 'Finance returned an invalid JSON response.');
        }

        try {
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $body = Utils::copyToString($stream, self::MAX_RESPONSE_BYTES + 1);
            $payload = strlen($body) <= self::MAX_RESPONSE_BYTES ? json_decode($body, false, 32, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $payload = null;
        }

        if ((! $payload instanceof stdClass && ! is_array($payload)) || $this->containsCredential($payload, $key)) {
            $this->fail('invalid_response', 'Finance returned an invalid JSON response.');
        }

        return $payload;
    }

    private function containsCredential(#[SensitiveParameter] mixed $value, #[SensitiveParameter] string $key): bool
    {
        if (is_string($value)) {
            return str_contains($value, $key);
        }

        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $name => $item) {
                if ((is_string($name) && str_contains($name, $key)) || $this->containsCredential($item, $key)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function fail(string $code, string $message): never
    {
        Log::warning('Finance budget request failed.', ['code' => $code]);

        throw new FinanceIntegrationException($code, $message);
    }
}
