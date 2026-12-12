<?php

use App\Models\AuditLog;
use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\Clinical1\VehicleRequirements;
use App\Services\DispatchAssignmentService;
use App\Services\ReservationAssignmentEligibilityService;
use Carbon\Carbon;
use Database\Seeders\VehicleCapabilitySeeder;
use Illuminate\Support\Facades\DB;

/*
 * Phase 3 preliminary gate: a dispatcher who keeps the reservation's vehicle but selects a
 * different driver. Existing policy (DispatchAssignmentService::validateManualPair) lets dispatch
 * pair any eligible driver with the vehicle, except for Clinic 1 transports, which keep the
 * permanent driver-to-vehicle assignment rule. These tests pin that behaviour.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 10, 22, 8, 0, 0, config('app.timezone')));
});

afterEach(function () {
    Carbon::setTestNow();
});

function p3dVehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('P3D-####'),
        'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1',
        'department' => 'Operations',
        'brand' => 'Phase',
        'model' => 'ThreeD',
        'capacity' => 4,
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'tank_capacity' => 50,
        'current_fuel' => 35,
        'current_odometer' => 100,
        'transmission_type' => 'automatic',
        'insurance_expiry' => '2027-10-22',
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $attributes));
}

function p3dDriver(?Vehicle $assignedVehicle, array $attributes = [], string $qualifiedFor = 'Service Vehicle'): Driver
{
    $driver = Driver::query()->create(array_merge([
        'first_name' => 'Phase',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P3D-LIC-####'),
        'license_class' => 'Professional',
        'clutch_authorization' => 'MT',
        'license_expiry' => '2027-10-22',
        'contact_number' => '09170000000',
        'email' => fake()->unique()->safeEmail(),
        'assigned_vehicle_id' => $assignedVehicle?->id,
        'status' => 'Available',
    ], $attributes));
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create(['driver_id' => $driver->id, 'vehicle_type' => $qualifiedFor]);

    return $driver;
}

function p3dReservation(Vehicle $vehicle, Driver $driver, array $attributes = []): Reservation
{
    $reservation = Reservation::query()->create(array_merge([
        'reservation_number' => fake()->unique()->bothify('P3D-RSV-####'),
        'patient_name' => null,
        'request_type' => 'Administrative Trip',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'pickup_location' => 'Hospital',
        'destination' => 'Clinic',
        'schedule_date' => '2026-10-24',
        'schedule_time' => '09:00:00',
        'priority' => 'Normal',
        'status' => 'Approved',
    ], $attributes));

    RoutePlan::query()->create([
        'route_number' => fake()->unique()->bothify('P3D-ROUTE-####'),
        'reservation_id' => $reservation->id,
        'origin' => 'Hospital',
        'destination' => 'Clinic',
        'priority' => 'Normal',
        'department' => 'Operations',
        'status' => 'Ready For Dispatch',
        'departure_date' => $reservation->schedule_date->toDateString(),
        'departure_time' => $reservation->schedule_time,
        'estimated_distance' => 10,
    ]);

    return $reservation->fresh();
}

function p3dDispatcher(): User
{
    return User::factory()->create(['role' => 'dispatcher', 'department' => 'Operations']);
}

/** @return array{reservation: array<string, mixed>, vehicles: array<int, array<string, mixed>>, drivers: array<int, array<string, mixed>>, dispatches: int, created_audits: int} */
function p3dState(Reservation $reservation): array
{
    return [
        'reservation' => $reservation->fresh()->only(['vehicle_id', 'driver_id', 'status']),
        'vehicles' => Vehicle::query()->orderBy('id')->get(['id', 'status', 'readiness_status'])->toArray(),
        'drivers' => Driver::query()->orderBy('id')->get(['id', 'status', 'assigned_vehicle_id'])->toArray(),
        'dispatches' => Dispatch::query()->count(),
        'created_audits' => AuditLog::query()->where('module', 'Dispatch Management')->where('action', 'Created')->count(),
    ];
}

it('saves the explicitly selected driver when the vehicle stays the same', function (bool $replacementHasOtherVehicle) {
    $vehicle = p3dVehicle();
    $assignedDriver = p3dDriver($vehicle);
    $replacementDriver = p3dDriver($replacementHasOtherVehicle ? p3dVehicle() : null);
    $permanentAssignments = Driver::query()->orderBy('id')->pluck('assigned_vehicle_id', 'id')->all();
    $reservation = p3dReservation($vehicle, $assignedDriver);

    $this->actingAs(p3dDispatcher())->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $vehicle->id,
        'driver_id' => $replacementDriver->id,
    ])->assertCreated();

    $dispatch = Dispatch::query()->where('reservation_id', $reservation->id)->sole();

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($replacementDriver->id)
        ->and($dispatch->trip_status)->toBe('Pending')
        ->and($dispatch->reservation->driver_id)->toBe($replacementDriver->id)
        ->and(Driver::query()->orderBy('id')->pluck('assigned_vehicle_id', 'id')->all())->toBe($permanentAssignments);
})->with(['replacement assigned to another vehicle' => true, 'replacement without a permanent vehicle' => false]);

it('saves the explicitly selected driver on a pending dispatch edit with the same vehicle', function () {
    $vehicle = p3dVehicle();
    $assignedDriver = p3dDriver($vehicle);
    $replacementDriver = p3dDriver(p3dVehicle());
    $reservation = p3dReservation($vehicle, $assignedDriver);
    $dispatch = Dispatch::query()->create([
        'dispatch_number' => 'P3D-DSP-0001',
        'reservation_id' => $reservation->id,
        'dispatch_date' => '2026-10-24',
        'departure_time' => '09:00:00',
        'trip_status' => 'Pending',
    ]);

    $this->actingAs(p3dDispatcher())->putJson(route('dispatch.update', $dispatch), [
        'dispatch_number' => $dispatch->dispatch_number,
        'trip_status' => 'Pending',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $replacementDriver->id,
    ])->assertOk();

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($replacementDriver->id);
});

it('rejects an ineligible replacement driver for the same vehicle without partial changes', function (array $driverAttributes, ?string $qualifiedFor, ?string $message) {
    $vehicle = p3dVehicle();
    $assignedDriver = p3dDriver($vehicle);
    $replacementDriver = p3dDriver(null, $driverAttributes, $qualifiedFor ?? 'Ambulance');
    $reservation = p3dReservation($vehicle, $assignedDriver);
    $before = p3dState($reservation);

    $response = $this->actingAs(p3dDispatcher())->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $vehicle->id,
        'driver_id' => $replacementDriver->id,
    ])->assertUnprocessable();

    expect($response->json('message'))->toBeString()->not->toBe('')
        ->and(p3dState($reservation))->toBe($before);

    if ($message !== null) {
        expect($response->json('message'))->toBe($message);
    }
})->with([
    'expired license' => [['license_expiry' => '2026-10-21'], 'Service Vehicle', null],
    'license expires before the trip' => [['license_expiry' => '2026-10-23'], 'Service Vehicle', "Driver's license expires before the requested trip date."],
    'driver not available' => [['status' => 'On Duty'], 'Service Vehicle', 'The selected driver is not available.'],
    'not qualified for the vehicle type' => [[], null, null],
]);

it('rejects a replacement driver with a conflicting assignment without partial changes', function () {
    $vehicle = p3dVehicle();
    $assignedDriver = p3dDriver($vehicle);
    $otherVehicle = p3dVehicle();
    $replacementDriver = p3dDriver($otherVehicle);
    $reservation = p3dReservation($vehicle, $assignedDriver);
    p3dReservation($otherVehicle, $replacementDriver, ['schedule_time' => '09:30:00']);
    $before = p3dState($reservation);

    $this->actingAs(p3dDispatcher())->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $vehicle->id,
        'driver_id' => $replacementDriver->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Driver already has a conflicting assignment during the requested schedule.');

    expect(p3dState($reservation))->toBe($before);
});

it('keeps unchanged valid assignments working whether or not the pair is submitted', function (bool $submitPair) {
    $vehicle = p3dVehicle();
    $driver = p3dDriver($vehicle);
    $reservation = p3dReservation($vehicle, $driver);

    $this->actingAs(p3dDispatcher())->postJson(route('dispatch.store'), array_merge(
        ['reservation_id' => $reservation->id],
        $submitPair ? ['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id] : [],
    ))->assertCreated();

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($driver->id)
        ->and(Dispatch::query()->where('reservation_id', $reservation->id)->count())->toBe(1);
})->with(['pair submitted' => true, 'pair omitted' => false]);

it('rejects a submitted driver without a vehicle instead of ignoring it', function () {
    $vehicle = p3dVehicle();
    $assignedDriver = p3dDriver($vehicle);
    $replacementDriver = p3dDriver(null);
    $reservation = p3dReservation($vehicle, $assignedDriver);
    $before = p3dState($reservation);

    $this->actingAs(p3dDispatcher())->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'driver_id' => $replacementDriver->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');

    expect(p3dState($reservation))->toBe($before);
});

it('dispatches a recommended same-vehicle pair through the same authorized workflow', function () {
    config(['services.dispatch_recommendations.enabled' => true]);
    $dispatcher = p3dDispatcher();
    $vehicle = p3dVehicle();
    $assignedDriver = p3dDriver($vehicle, ['status' => 'On Duty']);
    $replacementDriver = p3dDriver(null);
    $reservation = p3dReservation($vehicle, $assignedDriver);

    $recommended = $this->actingAs($dispatcher)
        ->getJson(route('dispatch.recommendation', $reservation))
        ->assertOk()
        ->json('recommended');

    expect($recommended)->toMatchArray(['vehicle_id' => $vehicle->id, 'driver_id' => $replacementDriver->id])
        ->and($reservation->fresh()->driver_id)->toBe($assignedDriver->id);

    $this->actingAs($dispatcher)->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $recommended['vehicle_id'],
        'driver_id' => $recommended['driver_id'],
    ])->assertCreated();

    expect($reservation->fresh()->driver_id)->toBe($replacementDriver->id);
});

it('rejects a recommended pair that became ineligible before submission', function () {
    config(['services.dispatch_recommendations.enabled' => true]);
    $dispatcher = p3dDispatcher();
    $vehicle = p3dVehicle();
    $assignedDriver = p3dDriver($vehicle, ['status' => 'On Duty']);
    $replacementDriver = p3dDriver(null);
    $reservation = p3dReservation($vehicle, $assignedDriver);

    $recommended = $this->actingAs($dispatcher)->getJson(route('dispatch.recommendation', $reservation))->json('recommended');
    $replacementDriver->update(['license_expiry' => '2026-10-23']);
    $before = p3dState($reservation);

    $this->actingAs($dispatcher)->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $recommended['vehicle_id'],
        'driver_id' => $recommended['driver_id'],
    ])->assertUnprocessable();

    expect(p3dState($reservation))->toBe($before);
});

it('keeps the permanent assignment rule for Clinic 1 transports', function () {
    $this->seed(VehicleCapabilitySeeder::class);
    config(['clinical1.enabled' => true, 'clinical1.reservation_creation_enabled' => true]);
    $receipt = DispatchReceipt::factory()->create(['priority' => 'ROUTINE', 'passenger_count' => 2]);
    $vehicle = p3dVehicle(['vehicle_type' => 'Ambulance']);
    $slugs = VehicleRequirements::capabilities($receipt);
    $vehicle->capabilities()->sync(VehicleCapability::query()->whereIn('slug', $slugs)->pluck('id'));
    config(['clinical1.verified_vehicles' => [$vehicle->id => ['passenger_seats' => 2, 'capabilities' => $slugs]]]);
    $assignedDriver = p3dDriver($vehicle, [], 'Ambulance');
    $replacementDriver = p3dDriver(null, [], 'Ambulance');
    $reservation = p3dReservation($vehicle, $assignedDriver, ['request_type' => 'patient_transfer']);
    DB::table('clinical1_reservation_links')->insert([
        'receipt_id' => $receipt->id, 'reservation_id' => $reservation->id, 'reviewed_by' => p3dDispatcher()->id,
    ]);
    $reservation = $reservation->fresh();
    $eligibility = app(ReservationAssignmentEligibilityService::class);

    expect($reservation->clinical1Receipt())->not->toBeNull()
        ->and($eligibility->assessForDispatch($reservation, $vehicle, $replacementDriver, requireAssignedPair: true)->failureCodes())
        ->toContain('driver_not_assigned_to_vehicle')
        ->and($eligibility->assessForDispatch($reservation, $vehicle, $assignedDriver, requireAssignedPair: true)->failureCodes())
        ->not->toContain('driver_not_assigned_to_vehicle');

    $before = p3dState($reservation);

    expect(fn () => DB::transaction(fn () => app(DispatchAssignmentService::class)
        ->validateManualPair($reservation, $vehicle->id, $replacementDriver->id)))
        ->toThrow(RuntimeException::class);

    expect(p3dState($reservation))->toBe($before);
});
