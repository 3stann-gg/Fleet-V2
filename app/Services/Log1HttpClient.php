<?php

namespace App\Services;

use App\Exceptions\Log1ApiException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Throwable;

final class Log1HttpClient
{
    private const SUPPLIER_PICKUP_BASE_URL = 'https://supply.djnrmhs.com/api/v1/integrations';

    public function __construct(private readonly HimsRequestBudget $budget) {}

    /** @param array<string, int|string> $query */
    public function getJson(string $path, array $query = []): array|stdClass
    {
        if (config('services.log1.enabled') !== true) {
            throw new Log1ApiException('INTEGRATION_DISABLED', 'LOG 1 integration is disabled.');
        }

        return $this->request($path, $query, retry: true);
    }

    /** @param array{page: int, per_page: int} $query */
    public function getSupplierPickups(array $query, bool $forPolling = false): array|stdClass
    {
        return $this->supplierRequest('/fleet/supplier-pickups', $query, $forPolling ? 'polling_enabled' : 'enabled');
    }

    public function getSupplierPickup(string $asn): array|stdClass
    {
        if (! self::validSupplierAsn($asn)) {
            throw new InvalidArgumentException('Invalid supplier ASN.');
        }

        return $this->supplierRequest('/fleet/supplier-pickups/'.rawurlencode($asn), [], 'enabled');
    }

    public static function validSupplierAsn(mixed $asn): bool
    {
        return is_string($asn) && preg_match('/\A[A-Za-z0-9._~-]{1,255}\z/', $asn) === 1
            && ! in_array($asn, ['.', '..'], true);
    }

    public static function supplierHostConfigured(): bool
    {
        $url = config('services.log1.outbound.base_url');

        return is_string($url) && rtrim($url, '/') === self::SUPPLIER_PICKUP_BASE_URL;
    }

    /** @param array<string, int> $query */
    private function supplierRequest(string $path, array $query, string $flag): array|stdClass
    {
        if (config('services.log2.supplier_pickups.'.$flag) !== true) {
            throw new Log1ApiException('INTEGRATION_DISABLED', 'Supplier pickup integration is disabled.');
        }

        if (! self::supplierHostConfigured()) {
            throw new Log1ApiException('SUPPLIER_PICKUP_API_NOT_CONFIGURED', 'Supplier pickup API configuration is incomplete.');
        }

        return $this->request($path, $query, retry: false);
    }

    /** @param array<string, int|string> $query */
    private function request(string $path, array $query, bool $retry): array|stdClass
    {
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new InvalidArgumentException('Invalid LOG 1 endpoint path.');
        }

        $baseUrl = config('services.log1.outbound.base_url');
        $key = config('services.log1.outbound.key');
        $url = is_string($baseUrl) && filter_var($baseUrl, FILTER_VALIDATE_URL) ? parse_url($baseUrl) : false;

        if (! is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url)) !== []
            || ! is_string($key) || ! preg_match('/\A[!-~]{1,256}\z/', $key)
        ) {
            throw new Log1ApiException('LOG1_API_NOT_CONFIGURED', 'LOG 1 API configuration is incomplete.');
        }

        $sharedBudget = rtrim($baseUrl, '/') === self::SUPPLIER_PICKUP_BASE_URL && (
            config('services.log2.supplier_pickups.enabled') === true || config('services.log2.supplier_pickups.polling_enabled') === true
        );

        try {
            $request = Http::acceptJson()
                ->withHeaders(['X-API-Key' => $key])
                ->withOptions(['verify' => true])
                ->withoutRedirecting()
                ->connectTimeout(2)
                ->timeout(5);

            if ($sharedBudget) {
                $request->beforeSending(fn () => $this->budget->reserve());
            }

            if ($retry) {
                $request->retry(2, 100, static fn (?Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && in_array($exception->response->status(), [502, 503, 504], true)), throw: false);
            }

            $response = $request->get(rtrim($baseUrl, '/').$path, $query);
        } catch (RequestException $failure) {
            $response = $failure->response;
        } catch (ConnectionException|GuzzleException) {
            throw new Log1ApiException('LOG1_API_CONNECTION_FAILED', 'Could not connect to the LOG 1 API.');
        }

        if ($sharedBudget && $response->status() === 429) {
            $this->budget->recordRetryAfter($response->header('Retry-After'));
        }

        if ($response->status() !== 200) {
            throw match ($response->status()) {
                401 => new Log1ApiException('LOG1_API_AUTHENTICATION_FAILED', 'LOG 1 rejected the API credential.'),
                403 => new Log1ApiException('LOG1_API_FORBIDDEN', 'LOG 1 denied access to this operation.'),
                404 => new Log1ApiException('LOG1_API_NOT_FOUND', 'The LOG 1 resource is unavailable.'),
                429 => new Log1ApiException('LOG1_API_RATE_LIMITED', 'LOG 1 API is rate-limited.'),
                default => new Log1ApiException('LOG1_API_UNAVAILABLE', 'LOG 1 API is unavailable.'),
            };
        }

        $body = $response->body();
        if (! preg_match('/\Aapplication\/json(?:\s*;|\z)/i', $response->header('Content-Type')) || strlen($body) > 1_048_576) {
            $this->invalidResponse();
        }

        try {
            $payload = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->invalidResponse();
        }

        if (! $payload instanceof stdClass && ! is_array($payload)) {
            $this->invalidResponse();
        }

        return $payload;
    }

    private function invalidResponse(): never
    {
        throw new Log1ApiException('LOG1_API_INVALID_RESPONSE', 'LOG 1 returned an invalid JSON response.');
    }
}
