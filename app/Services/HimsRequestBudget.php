<?php

namespace App\Services;

use App\Exceptions\Log1ApiException;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class HimsRequestBudget
{
    private const ATTEMPTS = 'hims:fleet:request-attempts';

    private const COOLDOWN = 'hims:fleet:retry-after';

    public function reserve(): void
    {
        $this->underLock(function (): void {
            $now = now();
            $time = $now->getTimestampMs();
            $attempts = array_values(array_filter(Cache::get(self::ATTEMPTS, []), fn (int $at): bool => $at > $time - 60_000));

            if ($this->retryAfterUntil() > $now->timestamp || count($attempts) >= 60) {
                throw new Log1ApiException('LOG1_API_RATE_LIMITED', 'The shared HIMS request limit has been reached.');
            }

            $attempts[] = $time;
            if (! Cache::put(self::ATTEMPTS, $attempts, 61)) {
                throw new RuntimeException;
            }
        });
    }

    public function recordRetryAfter(?string $header): void
    {
        $this->underLock(function () use ($header): void {
            $clock = now();
            $now = $clock->timestamp;
            $roundedUp = intdiv($clock->getTimestampMs() + 999, 1000);
            $value = trim($header ?? '');
            $date = strlen($value) === 29 ? DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new \DateTimeZone('UTC')) : false;
            $until = match (true) {
                preg_match('/\A[0-9]{1,9}\z/', $value) === 1 => $roundedUp + (int) $value,
                $date !== false && $date->format(DATE_RFC7231) === $value => $date->getTimestamp(),
                default => $roundedUp + 120,
            };
            $until = max($now + 1, $until, $this->retryAfterUntil());

            if (! Cache::put(self::COOLDOWN, $until, $until - $now)) {
                throw new RuntimeException;
            }
        });
    }

    public function retryAfterUntil(): int
    {
        try {
            return (int) Cache::get(self::COOLDOWN, 0);
        } catch (Throwable) {
            throw $this->unavailable();
        }
    }

    /** @param Closure(): void $operation */
    private function underLock(Closure $operation): void
    {
        try {
            Cache::lock('hims:fleet:request-budget-lock', 10)->block(1, $operation);
        } catch (Log1ApiException $error) {
            throw $error;
        } catch (Throwable) {
            throw $this->unavailable();
        }
    }

    private function unavailable(): Log1ApiException
    {
        return new Log1ApiException('HIMS_RATE_BUDGET_UNAVAILABLE', 'The shared HIMS request budget is unavailable.');
    }
}
