<?php

namespace App\Http\Middleware;

use App\Support\Log1IntegrationResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateLog1IntegrationKey
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $scope, string $integration = 'log1'): Response
    {
        $startedAt = hrtime(true);
        $requestId = Log1IntegrationResponse::requestId($request);

        $supplier = $integration === 'log2';
        $configuration = $supplier ? 'services.log2.supplier_pickups' : 'services.log1';
        if (config($configuration.($supplier ? '.status_enabled' : '.enabled')) !== true) {
            return Log1IntegrationResponse::prepare(
                Log1IntegrationResponse::error($request, 404, 'INTEGRATION_UNAVAILABLE', 'Integration is unavailable.'),
                $requestId,
            );
        }

        $secure = $this->usesHttps($request, config($configuration.'.inbound.trusted_proxies', []));
        $credential = $secure ? $this->authenticate($request->headers->all('X-API-Key'), $configuration.'.inbound.keys') : null;
        $bucket = $credential === null
            ? $integration.'-unauthenticated:'.hash('sha256', (string) $request->server('REMOTE_ADDR'))
            : $integration.'-key:'.$credential['id'];
        $limit = $credential === null ? 30 : 60;

        if (RateLimiter::hit($bucket, 60) > $limit) {
            $response = Log1IntegrationResponse::error($request, 429, 'RATE_LIMITED', 'Too many requests.');
            $response->headers->set('Retry-After', (string) max(1, RateLimiter::availableIn($bucket)));
        } elseif (! $secure) {
            $response = Log1IntegrationResponse::error($request, 400, 'HTTPS_REQUIRED', 'HTTPS is required.');
        } elseif ($credential === null) {
            $response = Log1IntegrationResponse::error($request, 401, 'INVALID_API_KEY', 'API key is missing or invalid.');
        } elseif (! in_array($scope, $credential['scopes'], true)) {
            $response = Log1IntegrationResponse::error($request, 403, 'INSUFFICIENT_SCOPE', 'API key does not permit this operation.');
        } else {
            $response = $next($request);
        }

        $log = [
            'request_id' => $requestId,
            'key_id' => $credential['id'] ?? null,
            'route' => $request->route()->getName(),
            'status' => $response->getStatusCode(),
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
        ];
        $probe = config('services.integration_https_probe');
        if (is_string($probe) && preg_match('/\A[a-f0-9]{32}\z/', $probe)
            && hash_equals($probe, (string) $request->header('X-Fleet-HTTPS-Probe'))) {
            $https = strtolower((string) $request->server('HTTPS'));
            $peer = (string) $request->server('REMOTE_ADDR');
            $log['https_probe'] = [
                'remote_addr' => filter_var($peer, FILTER_VALIDATE_IP) ?: null,
                'https' => in_array($https, ['', 'on', 'off', '0', '1'], true) ? $https : 'other',
                'forwarded_proto' => $this->forwardedProto($request),
                'laravel_is_secure' => $request->isSecure(),
                'integration_is_secure' => $secure,
            ];
        }
        Log::info($supplier ? 'LOG 2 integration request' : 'LOG 1 integration request', $log);

        return Log1IntegrationResponse::prepare($response, $requestId);
    }

    private function usesHttps(Request $request, array $trustedProxies): bool
    {
        if (in_array(strtolower((string) $request->server('HTTPS')), ['on', '1'], true)) {
            return true;
        }

        $trustedProxies = array_filter($trustedProxies, static fn ($proxy): bool => is_string($proxy)
            && ! str_contains($proxy, '*')
            && (! str_contains($proxy, '/') || preg_match('~/[1-9][0-9]{0,2}\z~', $proxy) === 1));

        return $this->forwardedProto($request) === 'https' && IpUtils::checkIp(
            (string) $request->server('REMOTE_ADDR'),
            $trustedProxies,
        ) && $request->isSecure();
    }

    private function forwardedProto(Request $request): string
    {
        $headers = $request->headers->all('X-Forwarded-Proto');
        if ($headers === []) {
            return 'absent';
        }
        $proto = count($headers) === 1 ? strtolower(trim($headers[0])) : '';

        return in_array($proto, ['http', 'https'], true) ? $proto : 'other';
    }

    /**
     * @param  list<string>  $headers
     * @return array{id: string, scopes: array} | null
     */
    private function authenticate(#[SensitiveParameter] array $headers, string $keysPath): ?array
    {
        if (count($headers) !== 1 || ! preg_match('/\A([A-Za-z][A-Za-z0-9_-]{0,63})\.([A-Za-z0-9_-]{43,128})\z/', $headers[0], $parts)) {
            return null;
        }

        [, $keyId, $secret] = $parts;
        $keys = config($keysPath);
        $key = is_array($keys) ? ($keys[$keyId] ?? null) : null;
        $digest = $key['digest'] ?? '';

        if (! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest)
            || ! hash_equals($digest, hash('sha256', $secret))
            || ($key['revoked'] ?? null) !== false
            || ! is_int($key['expires_at'] ?? null)
            || $key['expires_at'] <= now()->timestamp
        ) {
            return null;
        }

        return [
            'id' => $keyId,
            'scopes' => is_array($key['scopes'] ?? null) ? $key['scopes'] : [],
        ];
    }
}
