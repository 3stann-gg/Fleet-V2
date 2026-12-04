<?php

namespace App\Http\Middleware\Clinical1;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AuthenticateInboundRequest
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $rejection = $this->rejectIfUnauthorized($request);
        } catch (Throwable $failure) {
            Log::error('Clinic 1 inbound authentication unavailable.', ['exception_type' => $failure::class]);
            $rejection = response()->json(['message' => 'Integration is temporarily unavailable.'], 503);
        }

        $response = $rejection ?? $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function rejectIfUnauthorized(Request $request): ?Response
    {
        if (config('clinical1.enabled') !== true || config('clinical1.inbound_enabled') !== true) {
            return response()->json(['message' => 'Integration is unavailable.'], 404);
        }

        $secure = $this->usesHttps($request);
        $keyId = $secure ? $this->authenticate($request->headers->all('Authorization')) : null;
        $bucket = $keyId === null
            ? 'clinical1:unauthenticated:'.hash('sha256', (string) $request->server('REMOTE_ADDR'))
            : 'clinical1:authenticated';
        if (RateLimiter::hit($bucket, 60) > ($keyId === null ? 30 : 60)) {
            return response()->json(['message' => 'Too many requests.'], 429, [
                'Retry-After' => (string) max(1, RateLimiter::availableIn($bucket)),
            ]);
        }

        if (! $secure) {
            return response()->json(['message' => 'HTTPS is required.'], 400);
        }

        return $keyId === null
            ? response()->json(['message' => 'Bearer credential is missing or invalid.'], 401, ['WWW-Authenticate' => 'Bearer'])
            : null;
    }

    private function usesHttps(Request $request): bool
    {
        if (in_array(strtolower((string) $request->server('HTTPS')), ['on', '1'], true)) {
            return true;
        }

        $forwarded = $request->headers->all('X-Forwarded-Proto');
        $trustedProxies = array_filter(config('clinical1.inbound_trusted_proxies', []), static fn ($proxy): bool => is_string($proxy)
            && ! str_contains($proxy, '*')
            && (! str_contains($proxy, '/') || preg_match('~/[1-9][0-9]{0,2}\z~', $proxy) === 1));

        return count($forwarded) === 1 && strtolower(trim($forwarded[0])) === 'https'
            && IpUtils::checkIp((string) $request->server('REMOTE_ADDR'), $trustedProxies);
    }

    /** @param list<string> $headers */
    private function authenticate(#[SensitiveParameter] array $headers): ?string
    {
        if (count($headers) !== 1 || ! preg_match('/\A(?i:Bearer) (clinical1_[A-Za-z0-9_-]{1,54})\.([A-Za-z0-9_-]{43,128})\z/', $headers[0], $parts)) {
            return null;
        }

        [, $keyId, $secret] = $parts;
        $key = config('clinical1.inbound_keys')[$keyId] ?? null;
        $digest = $key['digest'] ?? null;
        if (! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest)
            || ! hash_equals($digest, hash('sha256', $secret))
            || ($key['revoked'] ?? null) !== false
            || ! is_int($key['expires_at'] ?? null)
            || $key['expires_at'] <= now()->timestamp) {
            return null;
        }

        return $keyId;
    }
}
