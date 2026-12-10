<?php

namespace Tests;

use App\Services\FinanceHostResolver;
use App\Services\FinanceHttpClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * Default-deny safeguards for the ordinary (in-memory SQLite) test suite.
 *
 * The MySQL concurrency suites use their own bootstrap and base test case and keep
 * their own disposable-database guards. Nothing in this class applies to them.
 */
final class TestEnvironmentGuard
{
    /**
     * Database drivers the ordinary suite may never connect to.
     *
     * @var list<string>
     */
    public const BLOCKED_DATABASE_DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlsrv'];

    /**
     * Process environment values the ordinary suite requires before Laravel boots.
     *
     * @var array<string, string>
     */
    public const REQUIRED_PROCESS_ENVIRONMENT = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'DB_URL' => '',
    ];

    /**
     * Local storage disks the application writes to during tests.
     *
     * @var list<string>
     */
    public const LOCAL_DISKS = ['local', 'public', 'finance_receipts'];

    /**
     * Reject an unsafe process environment before any application or database bootstrapping.
     *
     * Error messages name the variable but never echo its value, which may be a credential.
     *
     * @param  array<string, mixed>  $server
     */
    public static function assertProcessEnvironment(array $server): void
    {
        foreach (self::REQUIRED_PROCESS_ENVIRONMENT as $name => $expected) {
            if (($server[$name] ?? null) !== $expected) {
                throw new RuntimeException(
                    "Unsafe test environment: {$name} must be '{$expected}' for the ordinary test suite."
                );
            }
        }
    }

    /**
     * Apply every safeguard to a freshly bootstrapped application, before any test trait runs.
     */
    public static function protect(Application $app): void
    {
        self::assertApplicationConfiguration($app);
        self::guardDatabaseConnections($app);
        self::denyOutboundTransports($app);
    }

    /**
     * Verify the resolved configuration uses local, in-memory or array drivers only.
     */
    public static function assertApplicationConfiguration(Application $app): void
    {
        $config = $app['config'];
        $failures = [];

        if (! $app->environment('testing')) {
            $failures[] = 'the application environment must be testing';
        }

        if ($app->configurationIsCached()) {
            $failures[] = 'a cached configuration file is active';
        }

        if ($config->get('database.default') !== 'sqlite'
            || $config->get('database.connections.sqlite.driver') !== 'sqlite'
            || $config->get('database.connections.sqlite.database') !== ':memory:'
            || filled($config->get('database.connections.sqlite.url'))) {
            $failures[] = 'the default database must be in-memory SQLite';
        }

        $expectedDrivers = [
            'mail.default' => ['array'],
            'queue.default' => ['sync'],
            'cache.default' => ['array'],
            'session.driver' => ['array'],
            'filesystems.default' => ['local'],
            'filesystems.private_trip_proofs' => ['local'],
            'logging.default' => ['stack'],
            'broadcasting.default' => [null, 'null', 'log'],
        ];

        foreach ($expectedDrivers as $key => $allowed) {
            if (! in_array($config->get($key), $allowed, true)) {
                $failures[] = "{$key} must use a local test driver";
            }
        }

        foreach (self::LOCAL_DISKS as $disk) {
            if ($config->get("filesystems.disks.{$disk}.driver") !== 'local') {
                $failures[] = "the {$disk} disk must use the local driver";
            }
        }

        $logChannels = (array) $config->get('logging.channels.stack.channels', []);
        if (array_diff($logChannels, ['single', 'daily', 'null']) !== []) {
            $failures[] = 'the log stack must use local channels only';
        }

        if (filled($config->get('finance_expenses.clamav_socket'))) {
            $failures[] = 'the ClamAV socket must not be configured';
        }

        if ($failures !== []) {
            throw new RuntimeException('Unsafe test configuration: '.implode('; ', $failures).'.');
        }
    }

    /**
     * Refuse every database connection that is not in-memory SQLite, before a connection is attempted.
     */
    public static function guardDatabaseConnections(Application $app): void
    {
        /** @var DatabaseManager $database */
        $database = $app['db'];

        foreach (self::BLOCKED_DATABASE_DRIVERS as $driver) {
            $database->extend($driver, static function (array $config, string $name) use ($driver): never {
                throw new RuntimeException(
                    "Blocked test database connection [{$name}]: the {$driver} driver is not allowed in the ordinary test suite."
                );
            });
        }

        $database->extend('sqlite', static function (array $config, string $name) use ($app) {
            if (filled($config['url'] ?? null) || ! self::isDisposableSqliteDatabase($config['database'] ?? null)) {
                throw new RuntimeException(
                    "Blocked test database connection [{$name}]: only in-memory SQLite or a disposable SQLite file in the system temporary directory is allowed in the ordinary test suite."
                );
            }

            return $app['db.factory']->make($config, $name);
        });
    }

    /**
     * Allow in-memory SQLite, or a SQLite file a test created in the system temporary
     * directory (used by multi-process concurrency tests). Project and application
     * database files, such as database/database.sqlite, are never allowed.
     */
    public static function isDisposableSqliteDatabase(mixed $database): bool
    {
        if ($database === ':memory:') {
            return true;
        }

        if (! is_string($database) || $database === '' || ! is_file($database)) {
            return false;
        }

        $directory = realpath(dirname($database));
        $temporary = realpath(sys_get_temp_dir());

        if ($directory === false || $temporary === false) {
            return false;
        }

        $normalize = static fn (string $path): string => rtrim(strtolower(str_replace('\\', '/', $path)), '/').'/';

        return str_starts_with($normalize($directory), $normalize($temporary));
    }

    /**
     * Deny outbound HTTP and DNS by default. Tests opt in with fakes, mocks or synthetic doubles.
     */
    public static function denyOutboundTransports(Application $app): void
    {
        // Shared factory behind the Http facade (LOG 1, LOG 2, Clinical 1, TomTom, Gemini, Finance expense).
        $app->make(HttpFactory::class)->preventStrayRequests();

        // FinanceHttpClient is deliberately given its own factory, which the facade does not reach.
        $app->when(FinanceHttpClient::class)
            ->needs(HttpFactory::class)
            ->give(static fn (): HttpFactory => (new HttpFactory)->preventStrayRequests());

        // Finance clients resolve DNS directly to pin addresses, which bypasses HTTP fakes.
        $app->instance(FinanceHostResolver::class, new class extends FinanceHostResolver
        {
            public function addresses(string $host): array
            {
                throw new RuntimeException('Live DNS resolution is blocked in the test suite.');
            }
        });
    }
}
