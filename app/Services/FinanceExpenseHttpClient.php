<?php

namespace App\Services;

use App\Exceptions\FinanceIntegrationException;
use App\Support\FinanceExpenseResponse;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

final class FinanceExpenseHttpClient
{
    public const HOST = 'hospital-fms-hospital-fms.hostforgeplatforms.com';

    private const PATH = '/api/v1/integrations/fleet/expenses';

    private const MAX_REQUEST_BYTES = 16_384;

    public const MAX_INLINE_REQUEST_BYTES = 7_500_000;

    private const MAX_RESPONSE_BYTES = 1_048_576;

    public function __construct(private readonly Factory $http, private readonly FinanceHostResolver $resolver) {}

    public function configured(): bool
    {
        $key = config('finance_expenses.api_key');
        $timeout = filter_var(config('finance_expenses.timeout'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
        $connection = filter_var(config('finance_expenses.connect_timeout'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);

        return function_exists('curl_exec') && config('finance_expenses.api_base_url') === 'https://'.self::HOST
            && is_string($key) && preg_match('/\A[!-~]{1,256}\z/', $key) === 1
            && $key !== config('services.finance.outbound.key')
            && config('finance_expenses.cost_center_code') === 'FLEET-01'
            && $timeout !== false && $connection !== false && $connection <= $timeout
            && (! app()->isProduction() || in_array(config('cache.default'), ['database', 'redis'], true));
    }

    public function detail(string $id): array
    {
        return $this->send('GET', $this->idPath($id), [], $id);
    }

    public function page(string $since, ?string $cursor): array
    {
        $limit = 50;
        $query = ['updated_since' => $since, 'limit' => $limit];
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }

        return $this->send('GET', self::PATH, $query, limit: $limit);
    }

    public function encodeWrite(string $operation, #[SensitiveParameter] array $payload): ?string
    {
        try {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            return strlen($body) <= $this->requestLimit($operation) ? $body : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function write(string $operation, string $id, #[SensitiveParameter] array|string $payload): array
    {
        $body = is_string($payload) ? $payload : $this->encodeWrite($operation, $payload);
        if ($body === null || strlen($body) > $this->requestLimit($operation)) {
            return ['code' => 'unavailable'];
        }
        $path = $this->idPath($id);

        return match ($operation) {
            'submit' => $this->send('POST', self::PATH, $body, $id, $operation),
            'correct' => $this->send('PUT', $path, $body, $id, $operation),
            'cancel' => $this->send('POST', $path.'/cancel', $body, $id, $operation),
            default => ['code' => 'unavailable'],
        };
    }

    private function requestLimit(string $operation): int
    {
        return FinanceExpenseReceipts::inlineEnabled() && in_array($operation, ['submit', 'correct'], true)
            ? self::MAX_INLINE_REQUEST_BYTES : self::MAX_REQUEST_BYTES;
    }

    private function idPath(string $id): string
    {
        abort_unless(FinanceExpenseResponse::reference($id, 64), 422);

        return self::PATH.'/'.$id;
    }

    private function send(
        string $method,
        string $path,
        #[SensitiveParameter] array|string $input,
        ?string $id = null,
        ?string $operation = null,
        int $limit = 50,
    ): array {
        $gate = $method === 'GET' ? 'status_read_enabled' : 'write_enabled';
        if (config('finance_expenses.'.$gate) !== true || ! $this->configured()) {
            return ['code' => 'unavailable'];
        }

        $key = config('finance_expenses.api_key');
        $budget = new FinanceRequestBudget('expense');
        try {
            $receiptPrefix = '';
            if (is_string($input) && preg_match('~"content_base64":"([A-Za-z0-9+/=]{16,64})~', $input, $matches)) {
                $receiptPrefix = $matches[1];
            }
            $addresses = $this->resolver->addresses(self::HOST);
            foreach ($addresses as $address) {
                if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                    || IpUtils::checkIp($address, ['192.88.99.0/24', '224.0.0.0/4'])) {
                    return ['code' => 'unavailable'];
                }
            }
            if ($addresses === []) {
                return ['code' => 'unavailable'];
            }

            $response = $this->http->acceptJson()->asJson()->withHeaders(['X-API-Key' => $key])
                ->setHandler(new CurlHandler)
                ->withOptions([
                    'verify' => true, 'debug' => false, 'proxy' => '', 'protocols' => ['https'],
                    'curl' => [CURLOPT_RESOLVE => [self::HOST.':443:'.$addresses[0]]],
                ])->withoutRedirecting()
                ->timeout((int) config('finance_expenses.timeout'))
                ->connectTimeout((int) config('finance_expenses.connect_timeout'))
                ->withMiddleware(static function (callable $next): callable {
                    return static function (RequestInterface $request, array $options) use ($next): PromiseInterface {
                        $stream = Utils::streamFor();
                        $options['sink'] = FnStream::decorate($stream, [
                            'write' => static fn (string $chunk): int => $stream->tell() + strlen($chunk) > self::MAX_RESPONSE_BYTES ? 0 : $stream->write($chunk),
                        ]);

                        return $next($request, $options);
                    };
                })->beforeSending(fn () => $budget->reserve())
                ->send($method, 'https://'.self::HOST.$path, [$method === 'GET' ? 'query' : 'body' => $input]);

            if ($response->status() === 429) {
                $budget->recordRetryAfter($response->header('Retry-After'));

                return ['code' => 'rate_limited', 'wait' => 60];
            }
            if ($response->redirect() || preg_match('/\Aapplication\/json(?:\s*;|\z)/i', $response->header('Content-Type')) !== 1) {
                return ['code' => 'ambiguous'];
            }
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $raw = Utils::copyToString($stream, self::MAX_RESPONSE_BYTES + 1);
            $body = strlen($raw) <= self::MAX_RESPONSE_BYTES ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : null;
            if (! is_array($body) || $this->containsSensitiveData($body, $key, $receiptPrefix)) {
                return ['code' => 'ambiguous'];
            }
            if (! $response->successful()) {
                return $this->errorResult($response->status(), $body, $response->header('Retry-After'), $operation);
            }
            $laterStatus = $body['data']['status'] ?? null;
            if (in_array($laterStatus, FinanceExpenseResponse::FUTURE_STATUSES, true)
                && $id === ($body['data']['fleet_transaction_id'] ?? null) && ($body['data']['cost_center_code'] ?? null) === 'FLEET-01') {
                return ['code' => 'contract_change', 'status' => $laterStatus,
                    'at' => FinanceExpenseResponse::timestamp($body['data']['updated_at'] ?? null) ? $body['data']['updated_at'] : null];
            }
            $expected = $operation === 'submit' && ($body['duplicate'] ?? null) === false ? 201 : 200;
            if ($response->status() !== $expected || ($operation === 'submit' && $expected === 200 && ($body['duplicate'] ?? null) !== true)) {
                return ['code' => 'ambiguous'];
            }

            return ['code' => 'ok', 'data' => $id === null
                ? FinanceExpenseResponse::page($body, $limit)
                : FinanceExpenseResponse::detail($body, $id, $operation !== null)];
        } catch (FinanceIntegrationException $failure) {
            return ['code' => $failure->errorCode === 'rate_limited' ? 'rate_limited' : 'unavailable'];
        } catch (Throwable) {
            return ['code' => 'ambiguous'];
        }
    }

    private function errorResult(int $status, #[SensitiveParameter] array $body, string $retryAfter, ?string $operation): array
    {
        $code = $body['error'] ?? null;
        $allowed = match ($status) {
            401 => ['UNAUTHENTICATED'],
            403 => ['FORBIDDEN'],
            404 => ['NOT_FOUND'],
            409 => ['REQUEST_IN_PROGRESS', 'IDEMPOTENCY_CONFLICT', 'DUPLICATE_RECEIPT', 'INVALID_STATE'],
            422 => ['VALIDATION_FAILED', 'EVIDENCE_CHECKSUM_MISMATCH', 'PAYMENT_METHOD_NOT_SUPPORTED',
                FinanceExpenseReceipts::inlineEnabled()
                    ? (in_array($operation, ['submit', 'correct'], true) ? 'EVIDENCE_INVALID' : null)
                    : 'EVIDENCE_UNAVAILABLE',
            ],
            default => [],
        };
        if (! is_string($code) || ! in_array($code, $allowed, true) || ! is_string($body['message'] ?? null)) {
            return ['code' => 'ambiguous'];
        }

        return ['code' => strtolower($code),
            'wait' => $code === 'REQUEST_IN_PROGRESS' ? max(5, min(300, (int) $retryAfter)) : 0,
            'existing_reference' => FinanceExpenseResponse::reference($body['existing_reference'] ?? null) ? $body['existing_reference'] : null];
    }

    private function containsSensitiveData(
        #[SensitiveParameter] mixed $value,
        #[SensitiveParameter] string $key,
        #[SensitiveParameter] string $receiptPrefix,
    ): bool {
        if (is_string($value)) {
            return str_contains($value, $key) || str_contains($value, '/integrations/finance/evidence/')
                || ($receiptPrefix !== '' && str_contains($value, $receiptPrefix));
        }
        if (is_array($value)) {
            foreach ($value as $name => $item) {
                if ($name === 'content_base64' || (is_string($name) && $this->containsSensitiveData($name, $key, $receiptPrefix))
                    || $this->containsSensitiveData($item, $key, $receiptPrefix)) {
                    return true;
                }
            }
        }

        return false;
    }
}
