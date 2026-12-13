<?php

namespace App\Services;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class MySqlDeadlockRetryService
{
    public function run(Closure $callback, int $attempts = 3): mixed
    {
        if ($attempts < 1) {
            throw new \InvalidArgumentException('Deadlock retry attempts must be positive.');
        }

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (QueryException $exception) {
                if (! $this->isRetryableConflict($exception) || $attempt === $attempts) {
                    throw $exception;
                }

                usleep($attempt * 10_000);
            }
        }

        throw new \LogicException('The bounded deadlock retry loop ended unexpectedly.');
    }

    /**
     * A deadlock, or a MariaDB snapshot conflict: with innodb_snapshot_isolation ON (the MariaDB 11.8 default), a
     * REPEATABLE READ transaction that locks a row another transaction changed after its snapshot fails with error 1020.
     * Both abort only the failed attempt, so the whole transaction can safely run again on a fresh snapshot.
     */
    public function isRetryableConflict(QueryException $exception): bool
    {
        return $this->isMySqlDeadlock($exception) || $this->isMariaDbSnapshotConflict($exception);
    }

    public function isMySqlDeadlock(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '40001'
            && (int) ($exception->errorInfo[1] ?? 0) === 1213;
    }

    public function isMariaDbSnapshotConflict(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === 'HY000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1020;
    }
}
