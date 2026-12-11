<?php

use App\Services\FinanceExpenseHttpClient;
use App\Services\FinanceHostResolver;
use App\Services\FinanceHttpClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\MySqlConcurrency\Support\HarnessSafetyPolicy;
use Tests\TestEnvironmentGuard;

/*
| These tests prove the default-deny test environment. No test opens a real network
| connection: unsafe targets are loopback port 1 or synthetic hosts that are rejected
| before any transport runs.
*/

const SAFETY_LOOPBACK_URL = 'http://127.0.0.1:1/test-environment-probe';

function safetyPrivateProperty(object $object, string $property): mixed
{
    return (new ReflectionProperty($object, $property))->getValue($object);
}

/** @return array<string, string> */
function safetyPinnedPhpunitVariables(): array
{
    $document = simplexml_load_file(base_path('phpunit.xml'));
    $pinned = [];

    foreach ($document->php->server as $variable) {
        $pinned[(string) $variable['name']] = (string) $variable['value'];
    }

    return $pinned;
}

it('runs the ordinary suite on in-memory SQLite in the testing environment', function () {
    expect(app()->environment())->toBe('testing')
        ->and(app()->configurationIsCached())->toBeFalse()
        ->and(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:')
        ->and(config('database.connections.sqlite.url'))->toBeEmpty()
        ->and(DB::connection()->getDriverName())->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');

    TestEnvironmentGuard::assertProcessEnvironment($_SERVER);
    TestEnvironmentGuard::assertApplicationConfiguration(app());
});

it('rejects an unsafe process environment before Laravel boots without echoing values', function (array $overrides) {
    $server = array_replace(TestEnvironmentGuard::REQUIRED_PROCESS_ENVIRONMENT, $overrides);

    expect(fn () => TestEnvironmentGuard::assertProcessEnvironment($server))->toThrow(
        fn (RuntimeException $failure) => expect($failure->getMessage())->toStartWith('Unsafe test environment:')
            ->not->toContain('production-secret')
    );
})->with([
    'production environment' => [['APP_ENV' => 'production']],
    'MySQL default connection' => [['DB_CONNECTION' => 'mysql']],
    'file database' => [['DB_DATABASE' => 'C:/production-secret/fleet.sqlite']],
    'database URL' => [['DB_URL' => 'mysql://fleet:production-secret@db.example.invalid/fleet']],
    'missing database name' => [['DB_DATABASE' => null]],
]);

it('rejects unsafe resolved configuration', function (string $key, mixed $value) {
    $original = config($key);
    config([$key => $value]);

    try {
        expect(fn () => TestEnvironmentGuard::assertApplicationConfiguration(app()))
            ->toThrow(RuntimeException::class, 'Unsafe test configuration:');
    } finally {
        config([$key => $original]);
    }
})->with([
    'MySQL default connection' => ['database.default', 'mysql'],
    'SQLite file database' => ['database.connections.sqlite.database', 'C:/fleet/database.sqlite'],
    'SMTP mailer' => ['mail.default', 'smtp'],
    'database queue' => ['queue.default', 'database'],
    'redis cache' => ['cache.default', 'redis'],
    'database sessions' => ['session.driver', 'database'],
    'S3 default disk' => ['filesystems.default', 's3'],
    'S3 receipt disk' => ['filesystems.disks.finance_receipts.driver', 's3'],
    'Slack log stack' => ['logging.channels.stack.channels', ['single', 'slack']],
    'ClamAV socket' => ['finance_expenses.clamav_socket', '/run/clamd.sock'],
]);

it('blocks non-SQLite database connections before connecting', function (string $driver) {
    config(['database.connections.safety_probe' => [
        'driver' => $driver,
        'host' => '127.0.0.1',
        'port' => '1',
        'database' => 'fleet_production',
        'username' => 'fleet',
        'password' => 'production-secret',
    ]]);

    expect(fn () => DB::connection('safety_probe'))->toThrow(
        RuntimeException::class,
        "Blocked test database connection [safety_probe]: the {$driver} driver is not allowed"
    );
})->with(TestEnvironmentGuard::BLOCKED_DATABASE_DRIVERS);

it('blocks file-backed or URL-configured SQLite connections', function (array $connection) {
    config(['database.connections.safety_probe' => array_replace(config('database.connections.sqlite'), $connection)]);

    expect(fn () => DB::connection('safety_probe'))
        ->toThrow(RuntimeException::class, 'Blocked test database connection [safety_probe]');
})->with([
    'file outside the temporary directory' => [['database' => 'C:/fleet/safety-probe.sqlite']],
    'database URL' => [['url' => 'sqlite:///C:/fleet/database.sqlite']],
]);

it('blocks the application SQLite database file', function () {
    config(['database.connections.safety_probe' => array_replace(
        config('database.connections.sqlite'),
        ['database' => database_path('database.sqlite')],
    )]);

    expect(TestEnvironmentGuard::isDisposableSqliteDatabase(database_path('database.sqlite')))->toBeFalse()
        ->and(fn () => DB::connection('safety_probe'))
        ->toThrow(RuntimeException::class, 'Blocked test database connection [safety_probe]');
});

it('blocks temporary SQLite files that were not created empty during this test run', function (string $case) {
    $database = tempnam(sys_get_temp_dir(), 'fleet-safety-');
    $extra = null;

    if ($case === 'pre-existing file') {
        touch($database, time() - 86400);
    } elseif ($case === 'file with existing data') {
        file_put_contents($database, str_repeat('x', 4096));
    } elseif ($case === 'hard-linked file') {
        $extra = $database.'-link';
        expect(link($database, $extra))->toBeTrue();
    }

    try {
        config(['database.connections.safety_probe' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']]);

        expect(TestEnvironmentGuard::isDisposableSqliteDatabase($database))->toBeFalse()
            ->and(fn () => DB::connection('safety_probe'))
            ->toThrow(RuntimeException::class, 'Blocked test database connection [safety_probe]');
    } finally {
        DB::purge('safety_probe');
        if ($extra !== null) {
            unlink($extra);
        }
        unlink($database);
    }
})->with(['pre-existing file', 'file with existing data', 'hard-linked file']);

it('blocks a symbolic link in the temporary directory that points outside it', function () {
    $link = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fleet-safety-link-'.bin2hex(random_bytes(6)).'.sqlite';

    if (! @symlink(base_path('composer.json'), $link)) {
        $this->markTestSkipped('This operating system account cannot create symbolic links.');
    }

    try {
        expect(TestEnvironmentGuard::isDisposableSqliteDatabase($link))->toBeFalse();
    } finally {
        unlink($link);
    }
});

it('keeps allowing an approved temporary SQLite file after it receives data', function () {
    $database = tempnam(sys_get_temp_dir(), 'fleet-safety-');

    try {
        config(['database.connections.safety_probe' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']]);
        DB::connection('safety_probe')->statement('create table probe (id integer primary key)');
        DB::purge('safety_probe');

        clearstatcache(true, $database);
        expect(filesize($database))->toBeGreaterThan(0)
            ->and(DB::connection('safety_probe')->select('select count(*) as total from probe')[0]->total)->toBe(0);
    } finally {
        DB::purge('safety_probe');
        unlink($database);
    }
});

it('allows a disposable SQLite file in the system temporary directory', function () {
    $database = tempnam(sys_get_temp_dir(), 'fleet-safety-');

    try {
        config(['database.connections.safety_probe' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']]);

        expect(DB::connection('safety_probe')->getDriverName())->toBe('sqlite');
    } finally {
        DB::purge('safety_probe');
        unlink($database);
    }
});

it('still allows isolated secondary in-memory SQLite connections', function () {
    config(['database.connections.safety_probe' => config('database.connections.sqlite')]);

    $connection = DB::connection('safety_probe');

    expect($connection->getDriverName())->toBe('sqlite')
        ->and($connection->getDatabaseName())->toBe(':memory:')
        ->and($connection->getPdo())->not->toBe(DB::connection()->getPdo());

    DB::purge('safety_probe');
});

it('keeps external integration flags disabled and credentials empty by default', function () {
    $disabledFlags = [
        'services.log1.enabled', 'services.log1.delivery_booking_enabled',
        'services.log2.supplier_pickups.enabled', 'services.log2.supplier_pickups.booking_enabled',
        'services.log2.supplier_pickups.status_enabled', 'services.log2.supplier_pickups.polling_enabled',
        'clinical1.enabled', 'clinical1.inbound_enabled', 'clinical1.preview_enabled',
        'clinical1.reservation_creation_enabled', 'clinical1.transport_milestones_enabled',
        'clinical1.cancellation_enabled', 'clinical1.lifecycle_delivery_approved',
        'clinical1.boarding_delivery_approved', 'clinical1.status_outbox_enabled', 'clinical1.status_webhook_enabled',
        'services.finance.enabled', 'services.finance.budget_read_enabled', 'services.finance.expense_write_enabled',
        'finance_expenses.preparation_enabled', 'finance_expenses.write_enabled',
        'finance_expenses.status_read_enabled', 'finance_expenses.readiness_verified',
        'finance_expenses.evidence_delivery_enabled', 'finance_expenses.inline_receipts_enabled',
        'finance_expenses.auto_sync_enabled',
        'services.tomtom.planned_departure_enabled', 'services.tomtom.planned_proof_issuance_enabled',
        'services.tomtom.planned_apply_enabled', 'services.tomtom.planned_save_enabled',
        'services.route_estimates.provenance_recording_enabled',
        'fleet-notifications.occurrences.enabled', 'fleet-notifications.reconciliation.after_commit_enabled',
        'fleet-notifications.reconciliation.scheduled_recovery_enabled',
        'fleet-notifications.reconciliation.historical_enabled',
    ];

    foreach ($disabledFlags as $flag) {
        expect(config($flag))->toBeFalse("{$flag} must be disabled by default");
    }

    $emptyCredentials = [
        'services.tomtom.key', 'services.gemini.key', 'services.google_maps.key',
        'services.log1.outbound.base_url', 'services.log1.outbound.key',
        'services.finance.outbound.base_url', 'services.finance.outbound.key',
        'clinical1.api_base_url', 'clinical1.webhook_api_key', 'clinical1.webhook_signing_secret',
        'finance_expenses.api_base_url', 'finance_expenses.api_key', 'finance_expenses.clamav_socket',
        'services.postmark.key', 'services.resend.key', 'services.ses.key', 'services.ses.secret',
        'services.slack.notifications.bot_user_oauth_token', 'services.admin_seed.password',
        'filesystems.disks.s3.key', 'filesystems.disks.s3.secret', 'filesystems.disks.s3.bucket',
        'logging.channels.slack.url', 'database.connections.mysql.password',
    ];

    foreach ($emptyCredentials as $key) {
        expect(blank(config($key)))->toBeTrue("{$key} must be empty in the test environment");
    }
});

it('pins every external integration variable read by configuration in phpunit.xml', function () {
    $pinned = safetyPinnedPhpunitVariables();
    $prefixes = ['CLINICAL1_', 'LOG1_', 'LOG2_', 'FINANCE_', 'FLEET_NOTIFICATION_', 'FLEET_ROUTE_', 'GEMINI_',
        'TOMTOM_', 'GOOGLE_MAPS_', 'AWS_', 'POSTMARK_', 'RESEND_', 'SLACK_', 'PAPERTRAIL_', 'LOG_SLACK_'];
    $explicit = ['DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'DB_HOST', 'DB_USERNAME', 'DB_PASSWORD',
        'MAIL_MAILER', 'MAIL_URL', 'MAIL_HOST', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'QUEUE_CONNECTION',
        'CACHE_STORE', 'SESSION_DRIVER', 'FILESYSTEM_DISK', 'PRIVATE_TRIP_PROOF_STORAGE', 'LOG_CHANNEL',
        'LOG_STACK', 'REDIS_URL', 'REDIS_PASSWORD', 'INTEGRATION_HTTPS_PROBE', 'ADMIN_SEED_PASSWORD'];

    $missing = [];
    foreach (glob(config_path('*.php')) as $file) {
        preg_match_all("/env\\(\\s*'([A-Z0-9_]+)'/", file_get_contents($file), $matches);

        foreach (array_unique($matches[1]) as $name) {
            $external = in_array($name, $explicit, true)
                || collect($prefixes)->contains(fn (string $prefix): bool => str_starts_with($name, $prefix));

            if ($external && ! array_key_exists($name, $pinned)) {
                $missing[] = basename($file).': '.$name;
            }
        }
    }

    expect($missing)->toBe([]);
});

it('blocks unfaked Laravel HTTP requests from the shared client', function () {
    expect(Http::getFacadeRoot()->preventingStrayRequests())->toBeTrue()
        ->and(fn () => Http::get(SAFETY_LOOPBACK_URL))->toThrow(StrayRequestException::class);
});

it('still serves faked HTTP responses', function () {
    Http::fake([SAFETY_LOOPBACK_URL => Http::response(['ok' => true])]);

    expect(Http::get(SAFETY_LOOPBACK_URL)->json('ok'))->toBeTrue();
    Http::assertSentCount(1);
});

it('blocks the dedicated Finance budget client and the Finance expense client by default', function () {
    $budgetFactory = safetyPrivateProperty(app(FinanceHttpClient::class), 'http');
    $expenseFactory = safetyPrivateProperty(app(FinanceExpenseHttpClient::class), 'http');

    expect($budgetFactory)->toBeInstanceOf(Factory::class)
        ->and($budgetFactory)->not->toBe(Http::getFacadeRoot())
        ->and($budgetFactory->preventingStrayRequests())->toBeTrue()
        ->and(fn () => $budgetFactory->get(SAFETY_LOOPBACK_URL))->toThrow(StrayRequestException::class)
        ->and($expenseFactory)->toBe(Http::getFacadeRoot())
        ->and($expenseFactory->preventingStrayRequests())->toBeTrue();
});

it('blocks live DNS resolution used for Finance address pinning', function () {
    expect(fn () => app(FinanceHostResolver::class)->addresses('finance.example.invalid'))
        ->toThrow(RuntimeException::class, 'Live DNS resolution is blocked in the test suite.');
});

it('still supports an explicitly configured synthetic Finance integration test', function () {
    config([
        'services.finance.enabled' => true,
        'services.finance.budget_read_enabled' => true,
        'services.finance.outbound.base_url' => 'https://finance.test',
        'services.finance.outbound.key' => 'synthetic-finance-key',
        'services.finance.cost_center_code' => 'FLEET-01',
    ]);
    app()->when(FinanceHttpClient::class)->needs(Factory::class)->give(fn (): Factory => Http::getFacadeRoot());
    $this->mock(FinanceHostResolver::class)->shouldReceive('addresses')->once()
        ->with('finance.test')->andReturn(['1.2.3.4']);
    Http::fake(['https://finance.test/*' => Http::response(['fixture' => 'synthetic'], 200, ['Content-Type' => 'application/json'])]);

    $payload = app(FinanceHttpClient::class)->getBudgetJson(2026);

    expect(data_get($payload, 'fixture'))->toBe('synthetic');
    Http::assertSent(fn ($request): bool => $request->hasHeader('X-API-Key', 'synthetic-finance-key'));
});

it('captures mail in memory instead of delivering it', function () {
    Mail::raw('Test isolation probe', fn ($message) => $message->to('driver@example.com')->subject('Probe'));

    $transport = app('mailer')->getSymfonyTransport();

    expect(config('mail.default'))->toBe('array')
        ->and($transport)->toBeInstanceOf(ArrayTransport::class)
        ->and($transport->messages())->toHaveCount(1);
});

it('writes files to local disks only', function () {
    foreach (TestEnvironmentGuard::LOCAL_DISKS as $disk) {
        expect(Storage::disk($disk)->getAdapter())->toBeInstanceOf(LocalFilesystemAdapter::class);
    }

    expect(config('filesystems.default'))->toBe('local')
        ->and(config('filesystems.private_trip_proofs'))->toBe('local');
});

it('preserves the dedicated disposable MySQL concurrency harness', function () {
    $ordinary = simplexml_load_file(base_path('phpunit.xml'));
    $suites = [];
    foreach ($ordinary->testsuites->testsuite as $suite) {
        $suites[] = (string) $suite->directory;
    }

    expect($suites)->toBe(['tests/Unit', 'tests/Feature'])
        ->and(HarnessSafetyPolicy::HOST)->toBe('127.0.0.1')
        ->and(HarnessSafetyPolicy::PORT)->toBe('33087')
        ->and(HarnessSafetyPolicy::DATABASE)->toBe('fleet_concurrency_test')
        ->and(file_get_contents(base_path('tests/MySqlConcurrency/bootstrap.php')))
        ->toContain('HarnessSafetyPolicy::assertConfiguration')
        ->not->toContain('TestEnvironmentGuard');

    foreach (glob(base_path('phpunit.mysql-*.xml')) as $file) {
        $document = simplexml_load_file($file);
        $connection = null;
        foreach ($document->php->env as $env) {
            if ((string) $env['name'] === 'DB_CONNECTION') {
                $connection = $env;
            }
        }

        expect($connection)->not->toBeNull()
            ->and((string) $document['bootstrap'])->toBe('tests/MySqlConcurrency/bootstrap.php')
            ->and((string) $connection['value'])->toBe('mysql_concurrency')
            ->and((string) $connection['force'])->toBe('true');
    }
});

it('lets only the MySQL concurrency base case replace the ordinary guard', function () {
    $overrides = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('tests'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() === 'php' && preg_match('/^\s*(?:protected|public)\s+function\s+protectTestEnvironment\(/m', (string) file_get_contents($file->getPathname())) === 1) {
            $overrides[] = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
        }
    }
    sort($overrides);

    expect($overrides)->toBe(['tests/MySqlConcurrency/TestCase.php', 'tests/TestCase.php'])
        ->and(file_get_contents(base_path('tests/TestCase.php')))->toContain('TestEnvironmentGuard::protect($app);')
        ->and(file_get_contents(base_path('tests/MySqlConcurrency/TestCase.php')))
        ->toContain('TestEnvironmentGuard::protectDisposableMySql($app);')
        ->toContain('IsolatedMySqlEnvironment::assertSafe();');
});

it('keeps the non-database checks in the disposable MySQL guard', function (string $key, mixed $value) {
    $original = config($key);
    config([$key => $value]);

    try {
        expect(fn () => TestEnvironmentGuard::protectDisposableMySql(app()))
            ->toThrow(RuntimeException::class, 'Unsafe MySQL concurrency test configuration:');
    } finally {
        config([$key => $original]);
    }
})->with([
    'SMTP mailer' => ['mail.default', 'smtp'],
    'database queue' => ['queue.default', 'database'],
    'ClamAV socket' => ['finance_expenses.clamav_socket', '/run/clamd.sock'],
]);

it('rejects a non-testing environment in the disposable MySQL guard', function () {
    $original = app()['env'];
    app()['env'] = 'local';

    try {
        expect(fn () => TestEnvironmentGuard::protectDisposableMySql(app()))
            ->toThrow(RuntimeException::class, 'the application environment must be testing');
    } finally {
        app()['env'] = $original;
    }
});

it('denies outbound HTTP and DNS in the disposable MySQL guard', function () {
    TestEnvironmentGuard::protectDisposableMySql(app());

    expect(fn () => Http::get(SAFETY_LOOPBACK_URL))->toThrow(StrayRequestException::class)
        ->and(fn () => app(FinanceHostResolver::class)->addresses('finance.example.test'))
        ->toThrow(RuntimeException::class, 'Live DNS resolution is blocked in the test suite.');
});
