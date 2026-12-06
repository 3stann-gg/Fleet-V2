<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverLicenseCode;
use App\Models\DriverVehicleQualification;
use App\Models\HospitalFacility;
use App\Models\Reservation;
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

it('serializes duplicate manual creation and provider cancellation against reservation creation', function (string $competing): void {
    (new VehicleCapabilitySeeder)->run();
    $actor = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $receipt = DispatchReceipt::factory()->create(['needs' => [], 'priority' => 'ROUTINE', 'destination_zone' => 'OUTSIDE',
        'location_refs' => ['origin' => 'er-verified', 'destination' => 'hospital-verified']]);
    $pickup = HospitalFacility::create(['name' => 'Synthetic ER', 'address' => '1 Test Road', 'latitude' => 10.1, 'longitude' => 120.1, 'status' => true]);
    $destination = HospitalFacility::create(['name' => 'Synthetic Ward', 'address' => '2 Test Road', 'city' => 'Synthetic City', 'province' => 'Synthetic Province', 'latitude' => 10.2, 'longitude' => 120.2, 'status' => true]);
    $vehicle = Vehicle::create([
        'plate_number' => 'RACE-'.Str::random(8), 'vehicle_type' => 'Ambulance', 'brand' => 'Synthetic', 'model' => 'Test',
        'year_model' => 2020, 'fuel_type' => 'Diesel', 'capacity' => 4, 'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $vehicle->capabilities()->attach(VehicleCapability::where('slug', 'patient_transport')->value('id'));
    $configuration = [
        'clinical1.enabled' => true, 'clinical1.preview_enabled' => true, 'clinical1.reservation_creation_enabled' => true,
        'clinical1.cancellation_enabled' => $competing === 'cancel',
        'clinical1.verified_zones' => ['ER' => $pickup->id, 'WARD' => $destination->id],
        'clinical1.external_locations' => [
            'er-verified' => ['zone' => 'ER', 'facility_id' => $pickup->id, 'site_ref' => 'clinic-campus'],
            'hospital-verified' => ['zone' => 'OUTSIDE', 'facility_id' => $destination->id, 'site_ref' => 'external-campus'],
        ],
        'clinical1.verified_routes' => ['er-verified>hospital-verified' => true],
        'clinical1.verified_vehicles' => [$vehicle->id => ['passenger_seats' => 4, 'capabilities' => ['patient_transport']]],
    ];
    $context = 'clinical1-operate-'.Str::uuid();
    DatabaseBarrier::reset($context);
    $processes = [];
    foreach (['first' => 'create', 'second' => $competing] as $participant => $action) {
        $processes[$participant] = HarnessEnvironment::workerCommand(base_path(), 'clinical1-operate', [
            'barrier' => $context, 'participant' => $participant, 'configuration' => $configuration, 'action' => $action,
            'external_id' => $receipt->external_id, 'reviewer_id' => $actor->id, 'reference' => $receipt->request_ref,
            'proposal' => ['schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00', 'priority' => 'routine'],
        ]);
    }
    $results = collect((new ConcurrentProcessRunner)->run($processes))
        ->map(fn (array $process): array => json_decode($process['output'], true, flags: JSON_THROW_ON_ERROR));
    $codes = $results->pluck('status')->sort()->values()->all();
    $linked = $receipt->fresh()->linkedReservation();
    expect($results->pluck('connection_id')->unique()->count())->toBe(2)
        ->and($receipt->fresh()->status)->toBe('REQUESTED');
    if ($competing === 'cancel') {
        expect($codes)->toBeIn([[200, 201], [200, 409]])
            ->and($receipt->fresh()->cancelled_at)->not->toBeNull()
            ->and($linked?->status)->toBe(in_array(201, $codes, true) ? 'Cancelled' : null);
    } else {
        expect($codes)->toBe([201, 409])->and($linked?->status)->toBe('Pending');
    }
})->with(['create', 'cancel']);

it('serializes boarding and assignment independently against provider cancellation on MySQL', function (string $operation): void {
    $boarding = $operation === 'board';
    $driverUser = User::factory()->create(['role' => 'driver', 'status' => 'active']);
    $staff = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $vehicle = Vehicle::create([
        'plate_number' => 'RACE-'.Str::random(8), 'vehicle_type' => 'Service Vehicle', 'brand' => 'Synthetic', 'model' => 'Fixture',
        'year_model' => 2022, 'fuel_type' => 'Diesel', 'capacity' => 4, 'status' => $boarding ? 'On Trip' : 'Available',
        'readiness_status' => $boarding ? 'in_use' : 'ready', 'lto_vehicle_category' => 'M1', 'transmission_type' => 'automatic',
    ]);
    $driver = Driver::create([
        'first_name' => 'Synthetic', 'last_name' => 'Race', 'license_number' => 'CL1-'.Str::random(8), 'license_class' => 'Professional',
        'contact_number' => '09170000000', 'email' => Str::random(8).'@example.invalid',
        'assigned_vehicle_id' => $vehicle->id, 'user_id' => $driverUser->id,
        'status' => $boarding ? 'On Duty' : 'Available', 'clutch_authorization' => 'AT', 'license_expiry' => now()->addYear()->toDateString(),
    ]);
    (new VehicleCapabilitySeeder)->run();
    $vehicle->capabilities()->attach(VehicleCapability::where('slug', 'patient_transport')->value('id'));
    DriverLicenseCode::create(['driver_id' => $driver->id, 'code' => 'B']);
    DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);
    $receipt = DispatchReceipt::factory()->create(['needs' => []]);
    if ($boarding) {
        $receipt->forceFill(['pickup_arrived_at' => now()])->save();
    }
    $reservation = Reservation::create([
        'reservation_number' => 'SYN-CL1-'.Str::random(8), 'request_type' => 'patient_transfer', 'status' => $boarding ? 'Scheduled' : 'Pending',
        'pickup_location' => 'A', 'destination' => 'B', 'priority' => 'routine',
        'schedule_date' => today()->toDateString(), 'schedule_time' => '10:00',
        'vehicle_id' => $boarding ? $vehicle->id : null, 'driver_id' => $boarding ? $driver->id : null,
    ]);
    DB::table('clinical1_reservation_links')->insert([
        'receipt_id' => $receipt->id, 'reservation_id' => $reservation->id, 'reviewed_by' => $staff->id,
    ]);
    $dispatch = $boarding ? Dispatch::create([
        'dispatch_number' => 'SYN-CL1-'.Str::random(8), 'reservation_id' => $reservation->id,
        'dispatch_date' => today()->toDateString(), 'departure_time' => '10:00',
        'trip_status' => 'En Route', 'accepted_at' => now(), 'accepted_by' => $driverUser->id, 'started_at' => now(),
    ]) : null;
    $barrier = 'clinic1-board-'.Str::uuid();
    DatabaseBarrier::reset($barrier);
    $processes = [];
    foreach ([$operation, 'cancel'] as $action) {
        $processes[$action] = HarnessEnvironment::workerCommand(base_path(), 'clinical1-operate', [
            'barrier' => $barrier, 'participant' => $action, 'action' => $action,
            'configuration' => [
                'clinical1.enabled' => true, 'clinical1.cancellation_enabled' => true, 'clinical1.transport_milestones_enabled' => true,
                'clinical1.reservation_creation_enabled' => true,
                'clinical1.verified_vehicles' => [$vehicle->id => ['passenger_seats' => 4, 'capabilities' => ['patient_transport']]],
            ],
            'reviewer_id' => $boarding ? $driverUser->id : $staff->id, 'dispatch_id' => $dispatch?->id,
            'reservation_id' => $reservation->id, 'pair' => ['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id],
            'external_id' => $receipt->external_id,
            'reference' => $receipt->request_ref, 'reason' => 'REQUEST_WITHDRAWN',
        ]);
    }
    $results = collect((new ConcurrentProcessRunner)->run($processes))
        ->map(fn (array $process): array => json_decode($process['output'], true, flags: JSON_THROW_ON_ERROR));
    $codes = $results->pluck('status')->sort()->values()->all();
    $receipt->refresh();
    expect($results->pluck('connection_id')->unique()->count())->toBe(2);
    if ($boarding) {
        expect($codes)->toBeIn([[200, 409], [202, 409]])
            ->and($receipt->boarded_at !== null)->toBe(in_array(200, $codes, true))
            ->and($receipt->cancellation_requested_at !== null)->toBe(in_array(202, $codes, true))
            ->and($receipt->cancelled_at)->toBeNull()
            ->and($vehicle->fresh()->status)->toBe('On Trip');

        return;
    }

    $reservation->refresh();
    expect($codes)->toBeIn([[200, 200], [200, 422]])
        ->and($receipt->cancelled_at)->not->toBeNull()
        ->and($reservation->status)->toBe('Cancelled')
        ->and($reservation->vehicle_id)->toBeNull()
        ->and($reservation->driver_id)->toBeNull();
})->with(['board', 'assign']);
