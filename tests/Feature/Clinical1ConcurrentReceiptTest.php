<?php

use App\Models\Clinical1\DispatchReceipt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

it('returns one receipt when independent workers send simultaneous retries', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'clinic1-retry-');
    $workerFile = tempnam(sys_get_temp_dir(), 'clinic1-worker-');
    expect($database)->not->toBeFalse()->and($workerFile)->not->toBeFalse();

    $originalConnection = DB::getDefaultConnection();
    config(['database.connections.clinic1_concurrency' => [
        'driver' => 'sqlite', 'database' => $database, 'prefix' => '',
    ]]);
    $workers = [];

    try {
        DB::setDefaultConnection('clinic1_concurrency');
        (require glob(database_path('migrations/*_create_clinical1_dispatch_receipts_table.php'))[0])->up();
        $pdo = DB::connection()->getPdo();
        $pdo->exec('BEGIN IMMEDIATE');

        $worker = <<<'PHP'
        <?php

        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $kernel->bootstrap();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => $argv[1],
            'database.connections.sqlite.busy_timeout' => 10000,
            'cache.default' => 'array',
            'clinical1.enabled' => true,
            'clinical1.inbound_enabled' => true,
            'clinical1.inbound_keys' => ['clinical1_test' => [
                'digest' => hash('sha256', str_repeat('s', 43)), 'revoked' => false, 'expires_at' => now()->addHour()->timestamp,
            ]],
        ]);

        $request = Illuminate\Http\Request::create('/api/v1/integrations/clinical1/dispatch-requests', 'POST', [], [], [], [
            'HTTPS' => 'on',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer clinical1_test.'.str_repeat('s', 43),
            'HTTP_IDEMPOTENCY_KEY' => 'concurrent-synthetic-key',
        ], '{"request_ref":"concurrent-synthetic-ref","priority":"URGENT","pickup_zone":"ER","destination_zone":"WARD","needs":[],"passenger_count":1}');

        touch($argv[2]);
        $response = $kernel->handle($request);
        echo json_encode([$response->getStatusCode(), json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
        PHP;
        file_put_contents($workerFile, $worker);

        foreach (['first', 'second'] as $attempt) {
            $process = new Process([PHP_BINARY, $workerFile, $database, $workerFile.'.'.$attempt], base_path(), [
                'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $database, 'DB_URL' => '',
            ]);
            $process->setTimeout(20)->start();
            $workers[$attempt] = $process;
        }

        $deadline = microtime(true) + 8;
        foreach ($workers as $attempt => $process) {
            $readyFile = $workerFile.'.'.$attempt;
            while (! is_file($readyFile) && $process->isRunning() && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyFile, $process->getErrorOutput().$process->getOutput());
        }
        $pdo->exec('COMMIT');

        $responses = [];
        foreach ($workers as $process) {
            expect($process->wait())->toBe(0);
            $responses[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        expect(collect($responses)->pluck(0)->sort()->values()->all())->toBe([200, 201])
            ->and($responses[0][1])->toBe($responses[1][1])
            ->and($responses[0][1]['status'])->toBe('REQUESTED')
            ->and(DispatchReceipt::query()->count())->toBe(1);
    } finally {
        foreach ($workers as $attempt => $process) {
            $process->stop();
            if (is_file($workerFile.'.'.$attempt)) {
                unlink($workerFile.'.'.$attempt);
            }
        }
        DB::purge('clinic1_concurrency');
        DB::setDefaultConnection($originalConnection);
        unset($pdo);
        unlink($workerFile);
        unlink($database);
    }
});
