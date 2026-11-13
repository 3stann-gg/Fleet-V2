<?php

use App\Services\RouteEstimateDatabaseSupport;
use App\Services\RouteEstimateProvenanceService;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('recognizes only the supported database families and versions without opening PDO', function (string $driver, string $version, bool $expected): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldNotReceive('getPdo');
    $connection->shouldReceive('getDriverName')->andReturn($driver);
    $connection->shouldReceive('getServerVersion')->andReturn($version);
    expect(RouteEstimateDatabaseSupport::supported($connection))->toBe($expected);
})->with([
    ['mysql', '8.0.16', true], ['mysql', '8.4.13', true], ['mysql', '8.0.15', false],
    ['mysql', '11.8.8-MariaDB-ubu2404', true], ['mariadb', '11.8.8', true],
    ['mariadb', '11.8.9', true], ['mariadb', '11.8.7', false], ['mariadb', '10.11.8', false],
    ['mariadb', '11.9.0', false], ['mariadb', '12.0.1', false], ['pgsql', '17', false], ['sqlite', '', true],
]);

it('uses actual MariaDB identity even when the MySQL connection normalizes its version', function (): void {
    $connection = Mockery::mock(MySqlConnection::class);
    $connection->shouldNotReceive('getPdo');
    $connection->shouldReceive('getDriverName')->andReturn('mysql');
    $connection->shouldReceive('getServerVersion')->andReturn('11.8.8');
    $connection->shouldReceive('isMaria')->andReturn(true);
    expect(RouteEstimateDatabaseSupport::isMariaDb($connection))->toBeTrue()
        ->and(RouteEstimateDatabaseSupport::supported($connection))->toBeTrue();
});

function rpmFailure(string $state, int $code): QueryException
{
    $previous = new PDOException($code === 1213 ? 'Deadlock found when trying to get lock; try restarting transaction' : 'Synthetic database failure');
    $previous->errorInfo = [$state, $code, 'Synthetic diagnostics'];

    return new QueryException('isolated', 'synthetic statement', [], $previous);
}

it('preserves whole-transaction retry limits and cleanup for native MariaDB', function (string $state, int $code, int $failures, int $expectedAttempts, bool $succeeds): void {
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'mariadb']);
    $connection->statement('CREATE TABLE components (name TEXT PRIMARY KEY, value INTEGER NOT NULL)');
    foreach (['route', 'stops', 'revision', 'provenance', 'audit'] as $name) {
        $connection->insert('INSERT INTO components VALUES (?, 0)', [$name]);
    }
    $attempts = 0;
    $method = new ReflectionMethod(RouteEstimateProvenanceService::class, 'writerTransaction');
    $execute = function () use ($method, $connection, &$attempts, $state, $code, $failures): mixed {
        return $method->invoke(new RouteEstimateProvenanceService, $connection, function () use ($connection, &$attempts, $state, $code, $failures): string {
            expect($connection->table('components')->where('value', '<>', 0)->count())->toBe(0)
                ->and($connection->transactionLevel())->toBe(1)->and($connection->getPdo()->inTransaction())->toBeTrue();
            $connection->update('UPDATE components SET value = 1');
            if (++$attempts <= $failures) {
                throw rpmFailure($state, $code);
            }

            return 'committed';
        });
    };
    if ($succeeds) {
        expect($execute())->toBe('committed');
    } else {
        expect($execute)->toThrow(QueryException::class);
    }
    expect($attempts)->toBe($expectedAttempts)->and($connection->transactionLevel())->toBe(0)
        ->and($connection->getPdo()->inTransaction())->toBeFalse()
        ->and($connection->table('components')->where('value', $succeeds ? 1 : 0)->count())->toBe(5);
})->with([
    ['40001', 1213, 2, 3, true], ['40001', 1213, 3, 3, false],
    ['HY000', 1205, 1, 1, false], ['23000', 1062, 1, 1, false],
    ['HY000', 1213, 1, 1, false], ['40001', 9999, 1, 1, false],
]);

it('does not retry a nested MariaDB transaction', function (): void {
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'mariadb']);
    $connection->statement('CREATE TABLE nested_retry (value INTEGER)');
    $connection->beginTransaction();
    $attempts = 0;
    $method = new ReflectionMethod(RouteEstimateProvenanceService::class, 'writerTransaction');
    try {
        $execute = function () use ($method, $connection, &$attempts): mixed {
            return $method->invoke(new RouteEstimateProvenanceService, $connection, function () use (&$attempts): void {
                $attempts++;
                throw rpmFailure('40001', 1213);
            });
        };
        expect($execute)->toThrow(DeadlockException::class);
        expect($attempts)->toBe(1);
    } finally {
        if ($connection->getPdo()->inTransaction()) {
            $connection->rollBack(0);
        }
    }
});
