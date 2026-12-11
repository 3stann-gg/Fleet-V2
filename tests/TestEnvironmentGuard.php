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
 * their own disposable-database guards. Their base case applies protectDisposableMySql()
 * instead of protect(): the same non-database checks and outbound denial, without the
 * in-memory SQLite rule.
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
     * Unix time at which tests/bootstrap.php started this test run. Null means no run was recorded.
     */
    private static ?int $runStartedAt = null;

    /**
     * Normalized real paths of temporary SQLite files already approved in this run.
     *
     * @var array<string, true>
     */
    private static array $approvedSqliteFiles = [];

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
     * Safeguards for the disposable MySQL concurrency suites.
     *
     * The database itself is verified by Tests\MySqlConcurrency\Support\IsolatedMySqlEnvironment
     * (fixed loopback endpoint, instance sentinel, privilege check and advisory lock). This keeps
     * the remaining configuration checks and denies outbound HTTP and DNS.
     */
    public static function protectDisposableMySql(Application $app): void
    {
        $config = $app['config'];
        $failures = [];

        if (! $app->environment('testing')) {
            $failures[] = 'the application environment must be testing';
        }

        if ($app->configurationIsCached()) {
            $failures[] = 'a cached configuration file is active';
        }

        if ($config->get('mail.default') !== 'array') {
            $failures[] = 'mail.default must use a local test driver';
        }

        if ($config->get('queue.default') !== 'sync') {
            $failures[] = 'queue.default must use a local test driver';
        }

        if (filled($config->get('finance_expenses.clamav_socket'))) {
            $failures[] = 'the ClamAV socket must not be configured';
        }

        if ($failures !== []) {
            throw new RuntimeException('Unsafe MySQL concurrency test configuration: '.implode('; ', $failures).'.');
        }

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
            $path = $config['database'] ?? null;

            if (filled($config['url'] ?? null) || ! self::isDisposableSqliteDatabase($path)) {
                throw new RuntimeException(
                    "Blocked test database connection [{$name}]: only in-memory SQLite or an empty SQLite file created in the system temporary directory during this test run is allowed in the ordinary test suite."
                );
            }

            self::rememberDisposableSqliteDatabase($path);

            return $app['db.factory']->make($config, $name);
        });
    }

    /**
     * Record when this test run started. Temporary SQLite files must be newer than this.
     */
    public static function recordRunStart(): void
    {
        self::$runStartedAt ??= time();
    }

    /**
     * Allow in-memory SQLite, or a temporary SQLite file created by a test during this run
     * (used by multi-process concurrency tests).
     *
     * A file is accepted on its first connection only if it is a regular file that is not a
     * symbolic or hard link, its own resolved path is inside the system temporary directory,
     * it was modified after the run started, and it is still empty. Once accepted, the same
     * file may be reconnected for the rest of the run. Pre-existing files, copied databases
     * and project files such as database/database.sqlite are never allowed.
     */
    public static function isDisposableSqliteDatabase(mixed $database): bool
    {
        if ($database === ':memory:') {
            return true;
        }

        $file = self::resolveTemporaryFile($database);

        if ($file === null) {
            return false;
        }

        if (isset(self::$approvedSqliteFiles[$file])) {
            return true;
        }

        if (self::$runStartedAt === null) {
            return false;
        }

        clearstatcache(true, $database);
        $status = @stat($database);

        return $status !== false
            && $status['size'] === 0
            && $status['mtime'] >= self::$runStartedAt
            && $status['nlink'] <= 1;
    }

    /**
     * Allow later reconnections to a temporary SQLite file that passed the first-connection checks.
     */
    private static function rememberDisposableSqliteDatabase(mixed $database): void
    {
        $file = $database === ':memory:' ? null : self::resolveTemporaryFile($database);

        if ($file !== null) {
            self::$approvedSqliteFiles[$file] = true;
        }
    }

    /**
     * Return the normalized real path of a regular, non-link file inside the system temporary
     * directory, or null for anything else.
     */
    private static function resolveTemporaryFile(mixed $database): ?string
    {
        if (! is_string($database) || $database === '' || is_link($database) || ! is_file($database)) {
            return null;
        }

        $file = realpath($database);
        $temporary = realpath(sys_get_temp_dir());

        if ($file === false || $temporary === false) {
            return null;
        }

        $normalize = static fn (string $path): string => rtrim(strtolower(str_replace('\\', '/', $path)), '/');
        $file = $normalize($file);

        return str_starts_with($file, $normalize($temporary).'/') ? $file : null;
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
