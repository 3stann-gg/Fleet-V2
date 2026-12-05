<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\HospitalFacility;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\Clinical1\ReceiveDispatchRequest;
use Database\Seeders\VehicleCapabilitySeeder;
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

it('serializes duplicate manual creation and holds cancellation during a creation race', function (string $competing): void {
    (new VehicleCapabilitySeeder)->run();
    $actor = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $receipt = DispatchReceipt::factory()->create(['needs' => [], 'priority' => 'ROUTINE']);
    $pickup = HospitalFacility::create(['name' => 'Synthetic ER', 'address' => '1 Test Road', 'status' => true]);
    $destination = HospitalFacility::create(['name' => 'Synthetic Ward', 'address' => '2 Test Road', 'status' => true]);
    $vehicle = Vehicle::create([
        'plate_number' => 'RACE-'.Str::random(8), 'vehicle_type' => 'Ambulance', 'brand' => 'Synthetic', 'model' => 'Test',
        'year_model' => 2020, 'fuel_type' => 'Diesel', 'capacity' => 4, 'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $vehicle->capabilities()->attach(VehicleCapability::where('slug', 'patient_transport')->value('id'));
    $configuration = [
        'clinical1.enabled' => true, 'clinical1.preview_enabled' => true, 'clinical1.reservation_creation_enabled' => true,
        'clinical1.verified_zones' => ['ER' => $pickup->id, 'WARD' => $destination->id],
        'clinical1.verified_routes' => ['ER>WARD' => true],
        'clinical1.verified_vehicles' => [$vehicle->id => ['passenger_seats' => 4, 'capabilities' => ['patient_transport']]],
    ];
    $context = 'clinical1-operate-'.Str::uuid();
    DatabaseBarrier::reset($context);
    $processes = [];
    foreach (['first' => 'create', 'second' => $competing] as $participant => $action) {
        $processes[$participant] = HarnessEnvironment::workerCommand(base_path(), 'clinical1-operate', [
            'barrier' => $context, 'participant' => $participant, 'configuration' => $configuration, 'action' => $action,
            'external_id' => $receipt->external_id, 'reviewer_id' => $actor->id,
            'proposal' => ['schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00', 'priority' => 'routine'],
        ]);
    }
    $results = collect((new ConcurrentProcessRunner)->run($processes))
        ->map(fn (array $process): array => json_decode($process['output'], true, flags: JSON_THROW_ON_ERROR));
    expect($results->pluck('status')->sort()->values()->all())->toBe([201, 409])
        ->and($results->pluck('connection_id')->unique()->count())->toBe(2)
        ->and($receipt->fresh()->status)->toBe('REQUESTED')
        ->and(DB::table('clinical1_reservation_links')->where('receipt_id', $receipt->id)->count())->toBe(1)
        ->and(DB::table('reservations')->where('requested_by', $actor->id)->count())->toBe(1);
})->with(['create', 'cancel']);
