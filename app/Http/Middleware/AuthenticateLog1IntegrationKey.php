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
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $startedAt = hrtime(true);
        $requestId = Log1IntegrationResponse::requestId($request);

        if (config('services.log1.enabled') !== true) {
            return Log1IntegrationResponse::prepare(
                Log1IntegrationResponse::error($request, 404, 'INTEGRATION_UNAVAILABLE', 'Integration is unavailable.'),
                $requestId,
            );
        }

        $secure = $this->usesHttps($request);
        $credential = $secure ? $this->authenticate($request->headers->all('X-API-Key')) : null;
        $bucket = $credential === null
            ? 'log1-unauthenticated:'.hash('sha256', (string) $request->server('REMOTE_ADDR'))
            : 'log1-key:'.$credential['id'];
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

        Log::info('LOG 1 integration request', [
            'request_id' => $requestId,
            'key_id' => $credential['id'] ?? null,
            'route' => $request->route()->getName(),
            'status' => $response->getStatusCode(),
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
        ]);

        return Log1IntegrationResponse::prepare($response, $requestId);
    }

    private function usesHttps(Request $request): bool
    {
        if (in_array(strtolower((string) $request->server('HTTPS')), ['on', '1'], true)) {
            return true;
        }

        return IpUtils::checkIp(
            (string) $request->server('REMOTE_ADDR'),
            config('services.log1.inbound.trusted_proxies', []),
        ) && $request->isSecure();
    }

    /**
     * @param  list<string>  $headers
     * @return array{id: string, scopes: array} | null
     */
    private function authenticate(#[SensitiveParameter] array $headers): ?array
    {
        if (count($headers) !== 1 || ! preg_match('/\A([A-Za-z][A-Za-z0-9_-]{0,63})\.([A-Za-z0-9_-]{43,128})\z/', $headers[0], $parts)) {
            return null;
        }

        [, $keyId, $secret] = $parts;
        $keys = config('services.log1.inbound.keys');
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
