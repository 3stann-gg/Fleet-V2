<?php

use App\Models\Dispatch;
use App\Models\DispatchReassignment;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DriverLicenseCompatibilityService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 10, 22, 8, 0, 0, config('app.timezone')));
});

afterEach(function () {
    Carbon::setTestNow();
});

function p1bUser(string $role = 'dispatcher'): User
{
    return User::factory()->create(['role' => $role, 'department' => 'Operations']);
}

function p1bVehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('P1B-####'),
        'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1',
        'department' => 'Operations',
        'brand' => 'Phase',
        'model' => 'OneB',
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

function p1bDriver(Vehicle $vehicle, array $attributes = [], ?User $user = null): Driver
{
    $driver = Driver::query()->create(array_merge([
        'user_id' => $user?->id,
        'first_name' => 'Phase',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P1B-LIC-####'),
        'license_class' => 'Professional',
        'clutch_authorization' => 'MT',
        'license_expiry' => '2027-10-22',
        'contact_number' => '09170000000',
        'email' => fake()->unique()->safeEmail(),
        'assigned_vehicle_id' => $vehicle->id,
        'status' => 'Available',
    ], $attributes));
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create([
        'driver_id' => $driver->id,
        'vehicle_type' => $vehicle->vehicle_type,
    ]);

    return $driver;
}

function p1bReservation(Vehicle $vehicle, Driver $driver, array $attributes = [], ?int $routeMinutes = null): Reservation
{
    $reservation = Reservation::query()->create(array_merge([
        'reservation_number' => fake()->unique()->bothify('P1B-RSV-####'),
        'patient_name' => 'Phase 1B',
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
        'route_number' => fake()->unique()->bothify('P1B-ROUTE-####'),
        'reservation_id' => $reservation->id,
        'origin' => 'Hospital',
        'destination' => 'Clinic',
        'priority' => 'Normal',
        'department' => 'Operations',
        'status' => 'Ready For Dispatch',
        'departure_date' => $reservation->schedule_date->toDateString(),
        'departure_time' => $reservation->schedule_time,
        'estimated_distance' => 10,
        'estimated_time' => $routeMinutes,
    ]);

    return $reservation->fresh();
}

function p1bDispatch(Reservation $reservation, string $status = 'Pending'): Dispatch
{
    if ($status !== 'Pending') {
        $reservation->update(['status' => 'Scheduled']);
    }

    return Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('P1B-DSP-####'),
        'reservation_id' => $reservation->id,
        'dispatch_date' => $reservation->schedule_date->toDateString(),
        'departure_time' => $reservation->schedule_time,
        'trip_status' => $status,
    ]);
}

function p1bReservationPayload(Vehicle $vehicle, Driver $driver, array $overrides = []): array
{
    return array_merge([
        'reservation_number' => fake()->unique()->bothify('P1B-NEW-####'), 'patient_name' => null,
        'request_type' => 'staff_transport', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
        'pickup_location' => 'Hospital A', 'destination' => 'Hospital B',
        'schedule_date' => '2026-10-27', 'schedule_time' => '09:00',
        'priority' => 'routine', 'status' => 'Pending', 'contact_number' => '09170000000',
    ], $overrides);
}

/** @return array<string, mixed>|null */
function p1bCandidate(array $candidates, Vehicle $vehicle, Driver $driver): ?array
{
    return collect($candidates)->first(
        fn (array $candidate): bool => $candidate['vehicle_id'] === $vehicle->id && $candidate['driver_id'] === $driver->id
    );
}

it('dispatches an unchanged eligible pair for a driver without recorded history', function () {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver);

    expect($driver->experience)->toBeNull()
        ->and(Dispatch::query()->count())->toBe(0);

    $this->actingAs(p1bUser())->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertCreated();

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($driver->id)
        ->status->toBe('Approved');
});

it('revalidates an unchanged pair at dispatch time from current records', function (string $case) {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver);

    match ($case) {
        'driver on leave' => $driver->update(['status' => 'On Leave']),
        'license expired' => $driver->update(['license_expiry' => '2026-10-21']),
        'license expires before the trip' => $driver->update(['license_expiry' => '2026-10-23']),
        'dl code removed' => $driver->licenseCodes()->delete(),
        'transmission mismatch' => [$vehicle->update(['transmission_type' => 'manual']), $driver->update(['clutch_authorization' => 'AT'])],
        'qualification removed' => DriverVehicleQualification::query()->where('driver_id', $driver->id)->delete(),
        'vehicle in maintenance readiness' => $vehicle->update(['readiness_status' => 'maintenance']),
        'vehicle out of service' => $vehicle->update(['status' => 'Out of Service']),
        'driver schedule conflict' => p1bReservation(p1bVehicle(), $driver, ['schedule_time' => '10:00:00']),
        'vehicle schedule conflict' => p1bReservation($vehicle, p1bDriver(p1bVehicle()), ['schedule_time' => '08:30:00']),
    };
    $before = $reservation->fresh()->getAttributes();

    $this->actingAs(p1bUser())->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    expect($reservation->fresh()->getAttributes())->toBe($before)
        ->and(Dispatch::query()->where('reservation_id', $reservation->id)->exists())->toBeFalse();
})->with([
    'driver on leave',
    'license expired',
    'license expires before the trip',
    'dl code removed',
    'transmission mismatch',
    'qualification removed',
    'vehicle in maintenance readiness',
    'vehicle out of service',
    'driver schedule conflict',
    'vehicle schedule conflict',
]);

it('explains a dispatch-time rejection with the mandatory rule that failed', function (string $case, string $message) {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver);

    match ($case) {
        'license' => $driver->update(['license_expiry' => '2026-10-23']),
        'driver conflict' => p1bReservation(p1bVehicle(), $driver, ['schedule_time' => '10:00:00']),
        'vehicle conflict' => p1bReservation($vehicle, p1bDriver(p1bVehicle()), ['schedule_time' => '08:30:00']),
    };

    $this->actingAs(p1bUser())->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', $message);
})->with([
    ['license', "Driver's license expires before the requested trip date."],
    ['driver conflict', 'Driver already has a conflicting assignment during the requested schedule.'],
    ['vehicle conflict', 'Vehicle already has a conflicting reservation during the requested schedule.'],
]);

it('rejects a changed dispatch pair whose driver has a conflicting assignment without partial changes', function () {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver);
    $newVehicle = p1bVehicle();
    $newDriver = p1bDriver($newVehicle);
    p1bReservation(p1bVehicle(), $newDriver, ['schedule_time' => '09:30:00']);

    $this->actingAs(p1bUser())->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $newVehicle->id,
        'driver_id' => $newDriver->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Driver already has a conflicting assignment during the requested schedule.');

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($driver->id)
        ->and(Dispatch::query()->where('reservation_id', $reservation->id)->exists())->toBeFalse();
});

it('rejects a pending dispatch edit to a pair with an expiring license without partial changes', function () {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver);
    $dispatch = p1bDispatch($reservation);
    $newVehicle = p1bVehicle();
    $newDriver = p1bDriver($newVehicle, ['license_expiry' => '2026-10-23']);

    $this->actingAs(p1bUser())->putJson(route('dispatch.update', $dispatch), [
        'dispatch_number' => $dispatch->dispatch_number,
        'trip_status' => 'Pending',
        'vehicle_id' => $newVehicle->id,
        'driver_id' => $newDriver->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', "Driver's license expires before the requested trip date.");

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($driver->id)
        ->and($dispatch->fresh()->trip_status)->toBe('Pending');
});

it('applies mandatory eligibility when approving a driver and vehicle reassignment', function (string $case, string $message) {
    $dispatcher = p1bUser();
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver);
    $dispatch = p1bDispatch($reservation);
    $newVehicle = p1bVehicle();
    $newDriver = p1bDriver($newVehicle, $case === 'license' ? ['license_expiry' => '2026-10-23'] : []);

    if ($case === 'vehicle conflict') {
        p1bReservation($newVehicle, p1bDriver(p1bVehicle()), ['schedule_time' => '10:30:00']);
    }

    $reassignment = DispatchReassignment::query()->create([
        'dispatch_id' => $dispatch->id,
        'requested_by' => $dispatcher->id,
        'reason' => 'Phase 1B reassignment eligibility coverage.',
        'status' => 'Requested',
        'original_vehicle_id' => $vehicle->id,
        'original_driver_id' => $driver->id,
    ]);

    $this->actingAs($dispatcher)->postJson(route('dispatch.reassignments.approve', $reassignment), [
        'new_vehicle_id' => $newVehicle->id,
        'new_driver_id' => $newDriver->id,
    ])->assertUnprocessable()
        ->assertJsonPath('message', $message);

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($driver->id)
        ->and($reassignment->fresh()->status)->toBe('Requested')
        ->and($dispatch->fresh()->trip_status)->toBe('Pending');
})->with([
    ['license', "Driver's license expires before the requested trip date."],
    ['vehicle conflict', 'Vehicle already has a conflicting reservation during the requested schedule.'],
]);

it('revalidates the assigned pair when the driver accepts the dispatch', function () {
    $driverUser = p1bUser('driver');
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle, [], $driverUser);
    $reservation = p1bReservation($vehicle, $driver);
    $dispatch = p1bDispatch($reservation);
    $driver->update(['license_expiry' => '2026-10-23']);

    $this->actingAs($driverUser)->postJson(route('dispatch.accept', $dispatch))
        ->assertUnprocessable()
        ->assertJsonPath('message', "Driver's license expires before the requested trip date.");

    expect($dispatch->fresh()->trip_status)->toBe('Pending')
        ->and($reservation->fresh()->status)->toBe('Approved');
});

it('revalidates the assigned pair before the trip starts and leaves statuses unchanged on failure', function () {
    $driverUser = p1bUser('driver');
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle, [], $driverUser);
    $reservation = p1bReservation($vehicle, $driver);
    $dispatch = p1bDispatch($reservation, 'Assigned');
    $driver->update(['license_expiry' => '2026-10-23']);

    $this->actingAs($driverUser)->postJson(route('dispatch.transition', $dispatch), ['trip_status' => 'En Route'])
        ->assertUnprocessable()
        ->assertJsonPath('message', "Driver's license expires before the requested trip date.");

    expect($dispatch->fresh()->trip_status)->toBe('Assigned')
        ->and($reservation->fresh()->status)->toBe('Scheduled')
        ->and($vehicle->fresh()->status)->toBe('Available')
        ->and($driver->fresh()->status)->toBe('Available');
});

it('starts an eligible trip through the unchanged lifecycle', function () {
    $driverUser = p1bUser('driver');
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle, [], $driverUser);
    $reservation = p1bReservation($vehicle, $driver);
    $dispatch = p1bDispatch($reservation);

    $this->actingAs($driverUser)->postJson(route('dispatch.accept', $dispatch))->assertSuccessful();
    $this->postJson(route('dispatch.transition', $dispatch), ['trip_status' => 'En Route'])->assertSuccessful();

    expect($dispatch->fresh()->trip_status)->toBe('En Route')
        ->and($reservation->fresh()->status)->toBe('Scheduled')
        ->and($vehicle->fresh()->status)->toBe('On Trip')
        ->and($driver->fresh()->status)->toBe('On Duty');
});

it('rejects a delayed dispatch when the license expires before the delayed trip ends', function (string $expiry, int $status) {
    Carbon::setTestNow(Carbon::create(2026, 10, 22, 23, 0, 0, config('app.timezone')));
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle, ['license_expiry' => $expiry]);
    $reservation = p1bReservation($vehicle, $driver, ['schedule_date' => '2026-10-22', 'schedule_time' => '21:00:00']);

    $response = $this->actingAs(p1bUser())->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonPath('message', "Driver's license expires before the planned trip ends.");
    }
})->with([
    'expires on the planned date' => ['2026-10-22', 422],
    'valid through the delayed end' => ['2026-10-23', 201],
]);

it('applies license expiry to the whole planned trip using fleet calendar days', function (string $time, int $status) {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle, ['license_expiry' => '2026-10-25']);

    $response = $this->actingAs(p1bUser())->postJson(route('reservation.store'), p1bReservationPayload($vehicle, $driver, [
        'schedule_date' => '2026-10-25', 'schedule_time' => $time,
    ]))->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonPath('message', "Driver's license expires before the planned trip ends.");
    }
})->with([
    'trip ends before midnight' => ['09:00', 201],
    'trip ends exactly at midnight' => ['22:00', 201],
    'trip crosses midnight' => ['22:30', 422],
]);

it('compares license expiry with trip dates in the Asia/Manila timezone', function () {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle, ['license_expiry' => '2026-10-25']);
    $requiredAt = CarbonImmutable::parse('2026-10-25 16:30:00', 'UTC');

    $result = app(DriverLicenseCompatibilityService::class)->evaluate($driver, $vehicle, $requiredAt);

    expect(config('app.timezone'))->toBe('Asia/Manila')
        ->and($result['license_expiry_status']['state'])->toBe('expires_before_required_date');
});

it('detects reservation conflicts from each reservation planned interval', function (array $existing, ?int $routeMinutes, string $time, int $status) {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    p1bReservation($vehicle, $driver, $existing, $routeMinutes);

    $response = $this->actingAs(p1bUser())->postJson(route('reservation.store'), p1bReservationPayload($vehicle, $driver, [
        'schedule_date' => '2026-10-27', 'schedule_time' => $time,
    ]))->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonPath('message', 'Driver already has a conflicting assignment during the requested schedule.');
    }
})->with([
    'longer planned route overlaps' => [['schedule_date' => '2026-10-27', 'schedule_time' => '09:00:00'], 300, '12:00', 422],
    'request after a longer planned route' => [['schedule_date' => '2026-10-27', 'schedule_time' => '09:00:00'], 180, '12:00', 201],
    'multi-day trip beyond three days' => [['schedule_date' => '2026-10-23', 'schedule_time' => '09:00:00'], 7200, '09:00', 422],
    'midnight crossing trip' => [['schedule_date' => '2026-10-26', 'schedule_time' => '23:30:00'], null, '00:30', 422],
    'request contained in a longer trip' => [['schedule_date' => '2026-10-27', 'schedule_time' => '09:00:00'], 360, '11:00', 422],
    'request overlapping a later trip start' => [['schedule_date' => '2026-10-27', 'schedule_time' => '09:30:00'], null, '09:00', 422],
    'back to back default duration' => [['schedule_date' => '2026-10-27', 'schedule_time' => '07:00:00'], null, '09:00', 201],
    'shorter route keeps the default duration' => [['schedule_date' => '2026-10-27', 'schedule_time' => '08:00:00'], 30, '09:00', 422],
]);

it('ignores terminal reservations when checking conflicts', function (string $status) {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    p1bReservation($vehicle, $driver, ['schedule_date' => '2026-10-27', 'schedule_time' => '09:00:00', 'status' => $status], 600);

    $this->actingAs(p1bUser())->postJson(route('reservation.store'), p1bReservationPayload($vehicle, $driver, [
        'schedule_time' => '10:00',
    ]))->assertCreated();
})->with(['Completed', 'Cancelled', 'Rejected']);

it('marks candidate pairs that fail mandatory eligibility as not selectable', function () {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver);
    $busyVehicle = p1bVehicle();
    $busyDriver = p1bDriver($busyVehicle);
    p1bReservation(p1bVehicle(), $busyDriver, ['schedule_time' => '10:00:00']);

    $response = $this->actingAs(p1bUser())
        ->getJson(route('dispatch.candidate-vehicles', $reservation))
        ->assertSuccessful()
        ->assertJsonPath('no_eligible_pair_message', null);

    $busy = p1bCandidate($response->json('candidates'), $busyVehicle, $busyDriver);
    $current = p1bCandidate($response->json('candidates'), $vehicle, $driver);

    expect($busy['pair_selectable'])->toBeFalse()
        ->and($busy['eligibility']['eligible'])->toBeFalse()
        ->and(array_column($busy['eligibility']['failures'], 'code'))->toContain('driver_schedule_conflict')
        ->and($current['pair_selectable'])->toBeTrue()
        ->and($current['eligibility']['eligible'])->toBeTrue()
        ->and($current['selected'])->toBeTrue();
});

it('returns an actionable message when no emergency candidate pair is eligible', function () {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver, [
        'priority' => 'emergency', 'schedule_date' => '2026-10-22', 'schedule_time' => '08:00:00',
    ]);
    $driver->update(['license_expiry' => '2026-10-21']);

    $response = $this->actingAs(p1bUser())
        ->getJson(route('dispatch.candidate-vehicles', $reservation))
        ->assertSuccessful();

    expect($response->json('no_eligible_pair_message'))->toContain('No vehicle and driver pair currently meets the mandatory dispatch requirements')
        ->and(collect($response->json('candidates'))->every(fn (array $candidate): bool => $candidate['pair_selectable'] === false))->toBeTrue()
        ->and(collect($response->json('candidates'))->contains('selected', true))->toBeTrue();

    $this->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertUnprocessable();
    expect(Dispatch::query()->where('reservation_id', $reservation->id)->exists())->toBeFalse();
});

it('dispatches an eligible emergency reservation without an added approval step', function () {
    $vehicle = p1bVehicle();
    $driver = p1bDriver($vehicle);
    $reservation = p1bReservation($vehicle, $driver, [
        'priority' => 'emergency', 'schedule_date' => '2026-10-22', 'schedule_time' => '08:00:00',
    ]);

    $this->actingAs(p1bUser())->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertCreated()
        ->assertJsonPath('dispatch.trip_status', 'Pending');
});

it('keeps candidate comparison restricted and AI recommendation write routes absent', function () {
    $vehicle = p1bVehicle();
    $reservation = p1bReservation($vehicle, p1bDriver($vehicle));

    $this->actingAs(p1bUser('driver'))
        ->getJson(route('dispatch.candidate-vehicles', $reservation))
        ->assertForbidden();

    $this->actingAs(p1bUser())
        ->getJson(route('dispatch.recommendation', $reservation))
        ->assertNotFound();

    expect(Route::has('dispatch.reassignments.recommendation'))->toBeFalse()
        ->and(Route::has('reservation.apply-dispatch-recommendation'))->toBeFalse();
});

it('renders the candidate refresh control and no-eligible notice', function () {
    $component = file_get_contents(resource_path('views/components/dispatch/candidate-vehicle-comparison.blade.php'));
    $script = file_get_contents(public_path('assets/js/dispatch/dispatch-candidate-vehicles.js'));

    expect($component)
        ->toContain('data-candidate-refresh="{{ $prefix }}"')
        ->toContain('{{ $prefix }}CandidateNoEligible')
        ->and($script)
        ->toContain('no_eligible_pair_message')
        ->toContain('candidate.eligibility?.failures')
        ->not->toContain('pair_selectable = true');
});
