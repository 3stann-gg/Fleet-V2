<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Services\Clinical1\ReceiveDispatchRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MySqlConcurrency\Support\ConcurrentProcessRunner;
use Tests\MySqlConcurrency\Support\DatabaseBarrier;
use Tests\MySqlConcurrency\Support\HarnessEnvironment;

function clinical1MysqlFixture(string $reference): array
{
    return [
        'destination_zone' => 'WARD', 'needs' => [], 'passenger_count' => 1,
        'pickup_zone' => 'ER', 'priority' => 'ROUTINE', 'request_ref' => $reference,
    ];
}

it('serializes Clinic 1 receipt races on independent disposable MySQL connections', function (string $kind, array $expected): void {
    $context = 'clinic1-'.Str::uuid();
    $receipt = clinical1MysqlFixture($context);
    $key = $kind === 'reference' ? $context.'-second' : $context;
    $second = $kind === 'key' ? clinical1MysqlFixture($context.'-second') : $receipt;
    DatabaseBarrier::reset($context);

    $processes = [];
    foreach (['first' => [$receipt, $context], 'second' => [$second, $key]] as $participant => [$payload, $idempotencyKey]) {
        $processes[$participant] = HarnessEnvironment::workerCommand(base_path(), 'clinical1-receive', [
            'barrier' => $context, 'participant' => $participant, 'receipt' => $payload, 'key' => $idempotencyKey,
        ]);
    }

    $results = collect((new ConcurrentProcessRunner)->run($processes))
        ->map(fn (array $process): array => json_decode($process['output'], true, flags: JSON_THROW_ON_ERROR));
    $parentConnection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    $identifiers = $results->pluck('external_id')->filter();
    $receipts = DispatchReceipt::query()->whereIn('reference_digest', [
        hash('sha256', $receipt['request_ref']), hash('sha256', $second['request_ref']),
    ])->get();

    expect($results->pluck('status')->sort()->values()->all())->toBe($expected)
        ->and($results->pluck('connection_id')->unique()->all())->toHaveCount(2)
        ->and($results->pluck('connection_id')->all())->not->toContain($parentConnection)
        ->and($receipts)->toHaveCount(1)
        ->and($identifiers->unique()->values()->all())->toBe([$receipts->sole()->external_id]);
})->with([
    'identical requests' => ['identical', [200, 201]],
    'same key with a different provider reference' => ['key', [201, 409]],
    'same provider reference with changed key' => ['reference', [201, 409]],
]);

it('rolls back receipt identity claims and enforces all three MySQL unique constraints', function (): void {
    $reference = 'clinic1-rollback-'.Str::uuid();
    $payload = clinical1MysqlFixture($reference);
    $receiver = new ReceiveDispatchRequest;
    $scope = DispatchReceipt::query()->where('reference_digest', hash('sha256', $reference));

    expect(fn () => DB::transaction(function () use ($receiver, $payload, $reference): void {
        $receiver->receive($payload, $reference);
        throw new RuntimeException('Synthetic rollback');
    }))->toThrow(RuntimeException::class, 'Synthetic rollback');
    expect((clone $scope)->count())->toBe(0);

    [$persisted, $created] = $receiver->receive($payload, $reference);
    expect($created)->toBeTrue();
    $attributes = $persisted->only([
        'external_id', 'idempotency_digest', 'reference_digest', 'payload_digest',
        'request_ref', 'priority', 'pickup_zone', 'destination_zone', 'needs', 'passenger_count',
    ]);
    foreach (['external_id', 'idempotency_digest', 'reference_digest'] as $constraint) {
        $other = [
            ...$attributes,
            'external_id' => (string) Str::uuid(),
            'idempotency_digest' => hash('sha256', (string) Str::uuid()),
            'reference_digest' => hash('sha256', (string) Str::uuid()),
        ];
        $other[$constraint] = $attributes[$constraint];
        expect(fn () => DispatchReceipt::query()->create($other))->toThrow(UniqueConstraintViolationException::class);
    }

    [$retry, $retryCreated] = $receiver->receive($payload, $reference);
    expect($retryCreated)->toBeFalse()
        ->and($retry->external_id)->toBe($persisted->external_id)
        ->and($scope->count())->toBe(1);
});
