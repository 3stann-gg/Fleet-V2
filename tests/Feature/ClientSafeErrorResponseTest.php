<?php

use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ClientSafeError;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Sentinel strings that must never reach a client: driver text, a bound record value,
 * connection details and the SQL statement itself.
 *
 * @var list<string>
 */
const CLIENT_SAFE_SENTINELS = [
    'SENTINEL-DRIVER-TEXT',
    'SENTINEL-BOUND-VALUE',
    'sentinel-db.internal',
    'sentinel_schema',
    'SENTINEL_TABLE_SQL',
    'SQLSTATE',
    'Stack trace',
];

beforeEach(function () {
    config(['app.debug' => false]);
    Http::preventStrayRequests();
});

function clientSafeQueryFailure(): QueryException
{
    $driverError = new PDOException('SQLSTATE[45000]: <<Unknown error>>: 1644 SENTINEL-DRIVER-TEXT');
    $driverError->errorInfo = ['45000', 1644, 'SENTINEL-DRIVER-TEXT'];

    return new QueryException(
        'mysql',
        'update `SENTINEL_TABLE_SQL` set `notes` = ? where `id` = ?',
        ['SENTINEL-BOUND-VALUE', 7],
        $driverError,
        ['driver' => 'mysql', 'host' => 'sentinel-db.internal', 'port' => '3306', 'database' => 'sentinel_schema'],
    );
}

/**
 * Fail the first write to the given table with the sentinel database error, inside the
 * controller's own transaction.
 */
function clientSafeFailWritesTo(string $table, string $verb = 'update'): void
{
    DB::beforeExecuting(function (string $query) use ($table, $verb): void {
        $normalized = strtolower(str_replace(['`', '"'], '', $query));

        if (str_starts_with($normalized, $verb.' '.$table.' ')) {
            throw clientSafeQueryFailure();
        }
    });
}

function clientSafeFailReadsFrom(string $table): void
{
    DB::beforeExecuting(function (string $query) use ($table): void {
        $normalized = strtolower(str_replace(['`', '"'], '', $query));

        if (str_starts_with($normalized, 'select') && str_contains($normalized, 'from '.$table)) {
            throw clientSafeQueryFailure();
        }
    });
}

function assertNoClientLeak(TestResponse $response): void
{
    $content = (string) $response->getContent();

    foreach (CLIENT_SAFE_SENTINELS as $sentinel) {
        expect($content)->not->toContain($sentinel);
    }

    expect($content)->not->toContain(str_replace('\\', '\\\\', base_path()))
        ->and($content)->not->toContain(str_replace('\\', '/', base_path()))
        ->and($content)->not->toContain('vendor/laravel');
}

/** @return array{vehicle: Vehicle, driver: Driver, reservation: Reservation} */
function clientSafeFixtures(User $requester): array
{
    $vehicle = Vehicle::query()->create([
        'plate_number' => fake()->unique()->bothify('CSE-####'), 'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1', 'brand' => 'Synthetic', 'model' => 'Error Fixture',
        'capacity' => 4, 'fuel_type' => 'Gasoline', 'powertrain_type' => 'gasoline',
        'tank_capacity' => 50, 'current_fuel' => 35, 'current_odometer' => 100,
        'transmission_type' => 'automatic', 'insurance_expiry' => now()->addYear()->toDateString(),
        'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $driver = Driver::query()->create([
        'first_name' => 'Synthetic', 'last_name' => 'Driver',
        'license_number' => fake()->unique()->bothify('CSE-LIC-####'), 'license_class' => 'Professional',
        'license_expiry' => now()->addYear()->toDateString(), 'clutch_authorization' => 'AT',
        'contact_number' => '09000000000', 'status' => 'Available', 'assigned_vehicle_id' => $vehicle->id,
    ]);
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);

    $reservation = Reservation::query()->create([
        'reservation_number' => fake()->unique()->bothify('CSE-RSV-####'), 'requested_by' => $requester->id,
        'request_type' => 'Administrative Trip', 'department' => 'Synthetic Operations',
        'pickup_location' => 'Synthetic Origin', 'destination' => 'Synthetic Destination',
        'schedule_date' => now()->addDay()->toDateString(), 'schedule_time' => '09:00:00',
        'priority' => 'Normal', 'status' => 'Pending', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);

    return ['vehicle' => $vehicle, 'driver' => $driver, 'reservation' => $reservation];
}

function clientSafeFuelLog(Vehicle $vehicle, Driver $driver): FuelLog
{
    return FuelLog::query()->create([
        'fuel_number' => fake()->unique()->bothify('CSE-FUEL-####'), 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
        'fuel_amount' => 10, 'cost_per_liter' => 50, 'cost' => 500, 'odometer' => 100,
        'date' => today()->subDay(), 'refuel_time' => '08:00:00', 'fuel_type' => 'Gasoline',
    ]);
}

function clientSafeMaintenance(Vehicle $vehicle, string $status = 'Scheduled'): Maintenance
{
    return Maintenance::query()->create([
        'maintenance_number' => fake()->unique()->bothify('CSE-MNT-####'), 'vehicle_id' => $vehicle->id,
        'request_type' => 'Normal', 'maintenance_type' => 'Preventive Maintenance', 'description' => 'Synthetic inspection',
        'maintenance_date' => today(), 'priority' => 'Normal', 'status' => $status, 'cost' => 0,
    ]);
}

function clientSafeDispatch(Reservation $reservation, string $status = 'Completed'): Dispatch
{
    return Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('CSE-DSP-####'), 'reservation_id' => $reservation->id,
        'dispatch_date' => $reservation->schedule_date, 'departure_time' => '09:00:00', 'trip_status' => $status,
    ]);
}

it('hides a database failure while editing a fuel transaction and rolls the edit back', function () {
    Log::spy();
    $maintenance = User::factory()->create(['role' => 'maintenance']);
    $fixtures = clientSafeFixtures($maintenance);
    $fuelLog = clientSafeFuelLog($fixtures['vehicle'], $fixtures['driver']);
    clientSafeFailWritesTo('fuel_logs');

    $response = $this->actingAs($maintenance)->putJson(route('fuel.update', $fuelLog), [
        'date' => today()->subDay()->toDateString(), 'refuel_time' => '09:15', 'cost_per_liter' => '61.50',
        'fuel_station' => null, 'receipt_number' => 'OR-001', 'payment_method' => 'Cash', 'notes' => 'Synthetic edit',
    ]);

    $response->assertStatus(500)->assertJsonPath('success', false);
    assertNoClientLeak($response);
    expect($response->json('message'))->toStartWith(ClientSafeError::GENERIC_MESSAGE)
        ->and($fuelLog->fresh()->cost_per_liter)->toEqual('50.00');

    preg_match('/Reference: ([A-Z0-9]{12})\./', (string) $response->json('message'), $matches);

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($matches): bool {
        $logged = $message.json_encode($context);

        foreach (CLIENT_SAFE_SENTINELS as $sentinel) {
            if ($sentinel !== 'SQLSTATE' && str_contains($logged, $sentinel)) {
                return false;
            }
        }

        return $context['incident'] === ($matches[1] ?? null)
            && $context['exception_type'] === QueryException::class
            && $context['sqlstate'] === '45000'
            && $context['route'] === 'fuel.update';
    });
});

it('hides a database failure while rejecting a reservation', function () {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $reservation = clientSafeFixtures($dispatcher)['reservation'];
    clientSafeFailWritesTo('reservations');

    $response = $this->actingAs($dispatcher)->postJson(route('reservation.reject', $reservation));

    $response->assertStatus(500);
    assertNoClientLeak($response);
    expect($reservation->fresh()->status)->toBe('Pending');
});

it('hides a database failure while archiving a dispatch but keeps its business-rule message', function () {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $reservation = clientSafeFixtures($dispatcher)['reservation'];
    $completed = clientSafeDispatch($reservation);

    $this->actingAs($dispatcher)->postJson(route('dispatch.archive', $completed))
        ->assertUnprocessable()
        ->assertJsonPath('message', "Dispatch {$completed->dispatch_number} cannot be archived because its current status is Completed.");

    $pending = clientSafeDispatch($reservation, 'Pending');
    clientSafeFailWritesTo('dispatch');

    $response = $this->actingAs($dispatcher)->postJson(route('dispatch.archive', $pending));

    $response->assertStatus(500);
    assertNoClientLeak($response);
    expect($pending->fresh()->archived_at)->toBeNull();
});

it('hides a database failure while archiving maintenance but keeps its business-rule message', function () {
    $maintenanceUser = User::factory()->create(['role' => 'maintenance']);
    $vehicle = clientSafeFixtures($maintenanceUser)['vehicle'];
    $inProgress = clientSafeMaintenance($vehicle, 'In Progress');

    $this->actingAs($maintenanceUser)->postJson(route('maintenance.archive', $inProgress))
        ->assertUnprocessable()
        ->assertJsonPath('message', "Maintenance {$inProgress->maintenance_number} cannot be archived while In Progress.");

    $scheduled = clientSafeMaintenance($vehicle);
    clientSafeFailWritesTo('maintenances');

    $response = $this->actingAs($maintenanceUser)->postJson(route('maintenance.archive', $scheduled));

    $response->assertStatus(500);
    assertNoClientLeak($response);
    expect($scheduled->fresh()->archived_at)->toBeNull();
});

it('hides a database failure in bulk dispatch archiving that used a separate error field', function () {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $pending = clientSafeDispatch(clientSafeFixtures($dispatcher)['reservation'], 'Pending');
    clientSafeFailWritesTo('dispatch');

    $response = $this->actingAs($dispatcher)->postJson(route('dispatch.bulkArchive'), ['dispatch_ids' => [$pending->id]]);

    $response->assertStatus(500);
    assertNoClientLeak($response);
});

it('does not leak a database failure from vehicle management', function () {
    $fleetManager = User::factory()->create(['role' => 'fleet_manager']);
    $vehicle = clientSafeFixtures($fleetManager)['vehicle'];
    clientSafeFailWritesTo('vehicles');

    $response = $this->actingAs($fleetManager)->postJson(route('vehicles.archive', $vehicle));

    expect($response->status())->toBeGreaterThanOrEqual(500);
    assertNoClientLeak($response);
});

it('does not leak a database failure from report data', function () {
    $fleetManager = User::factory()->create(['role' => 'fleet_manager']);
    clientSafeFailReadsFrom('vehicles');

    $response = $this->actingAs($fleetManager)->getJson(route('reports.data'));

    expect($response->status())->toBeGreaterThanOrEqual(500);
    assertNoClientLeak($response);
});

it('does not leak a database failure from a LOG 1 integration handler', function () {
    config([
        'services.log1.enabled' => true,
        'services.log1.inbound.keys' => ['log1-test' => [
            'digest' => hash('sha256', str_repeat('s', 43)), 'scopes' => ['transport:read'],
            'expires_at' => now()->addHour()->timestamp, 'revoked' => false,
        ]],
        'services.log1.inbound.shipment_links' => ['284' => '1'],
        'services.log1.inbound.trusted_proxies' => [],
    ]);
    clientSafeFailReadsFrom('reservations');

    $response = $this->getJson(
        'https://fleet.test/api/v1/integrations/shipments/284/transport-status',
        ['X-API-Key' => 'log1-test.'.str_repeat('s', 43)],
    );

    $response->assertServiceUnavailable()->assertJsonPath('error.code', 'SERVICE_UNAVAILABLE');
    assertNoClientLeak($response);
});

it('keeps validation errors useful after a guarded endpoint fails', function () {
    $maintenance = User::factory()->create(['role' => 'maintenance']);
    $fixtures = clientSafeFixtures($maintenance);
    $fuelLog = clientSafeFuelLog($fixtures['vehicle'], $fixtures['driver']);

    $this->actingAs($maintenance)->putJson(route('fuel.update', $fuelLog), ['cost_per_liter' => 'not-a-number'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cost_per_liter']);
});

it('classifies which exception messages a client may see', function () {
    expect(ClientSafeError::isClientSafe(clientSafeQueryFailure()))->toBeFalse()
        ->and(ClientSafeError::isClientSafe(new RuntimeException('Thrown outside application code')))->toBeFalse()
        ->and(ClientSafeError::isClientSafe(new ErrorException('Undefined array key')))->toBeFalse()
        ->and(ClientSafeError::isClientSafe(new TypeError('Internal type error')))->toBeFalse()
        ->and(ClientSafeError::isClientSafe(ValidationException::withMessages(['field' => 'Readable rule.'])))->toBeTrue()
        ->and(ClientSafeError::isClientSafe(new ConflictHttpException('Deliberate conflict.')))->toBeTrue();

    $masked = ClientSafeError::from(new RuntimeException('Internal detail SENTINEL-DRIVER-TEXT'), 409);

    expect($masked->status)->toBe(500)
        ->and($masked->message)->not->toContain('SENTINEL')
        ->and($masked->reference)->toMatch('/^[A-Z0-9]{12}$/');

    $conflict = ClientSafeError::from(new ConflictHttpException('Deliberate conflict.'), 409);

    expect($conflict->status)->toBe(409)
        ->and($conflict->message)->toBe('Deliberate conflict.')
        ->and($conflict->reference)->toBeNull();
});
