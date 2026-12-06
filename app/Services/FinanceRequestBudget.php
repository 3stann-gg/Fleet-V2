<?php

namespace App\Services;

use App\Exceptions\FinanceIntegrationException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class FinanceRequestBudget
{
    public function __construct(private readonly string $scope = 'budget') {}

    public function reserve(): void
    {
        $this->underLock(function (): void {
            $clock = now();
            $time = $clock->getTimestampMs();
            $attempts = array_values(array_filter(Cache::get('finance:fleet:'.$this->scope.'-request-attempts', []), fn (int $at): bool => $at > $time - 60_000));

            if ((int) Cache::get('finance:fleet:'.$this->scope.'-retry-after', 0) > $clock->timestamp || count($attempts) >= 60) {
                throw new FinanceIntegrationException('rate_limited', 'The Finance request limit has been reached.');
            }

            $attempts[] = $time;
            if (! Cache::put('finance:fleet:'.$this->scope.'-request-attempts', $attempts, 61)) {
                throw new RuntimeException;
            }
        });
    }

    public function recordRetryAfter(?string $header): void
    {
        $this->underLock(function () use ($header): void {
            $clock = now();
            $roundedUp = intdiv($clock->getTimestampMs() + 999, 1000);
            $value = trim($header ?? '');
            $date = strlen($value) === 29 ? DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new DateTimeZone('UTC')) : false;
            $until = match (true) {
                preg_match('/\A[0-9]{1,9}\z/', $value) === 1 => $roundedUp + (int) $value,
                $date !== false && $date->format(DATE_RFC7231) === $value => $date->getTimestamp(),
                default => $roundedUp + 60,
            };
            $until = max($clock->timestamp + 1, $until, (int) Cache::get('finance:fleet:'.$this->scope.'-retry-after', 0));

            if (! Cache::put('finance:fleet:'.$this->scope.'-retry-after', $until, $until - $clock->timestamp)) {
                throw new RuntimeException;
            }
        });
    }

    /** @param  Closure(): void  $operation */
    private function underLock(Closure $operation): void
    {
        try {
            Cache::lock('finance:fleet:'.$this->scope.'-request-lock', 10)->block(1, $operation);
        } catch (FinanceIntegrationException $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new FinanceIntegrationException('unavailable', 'The Finance request budget is unavailable.');
        }
    }
}
