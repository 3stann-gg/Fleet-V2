<?php

use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ReservationAssignmentEligibilityService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 10, 22, 8, 0, 0, config('app.timezone')));
});

afterEach(function () {
    Carbon::setTestNow();
});

function dcUser(string $role = 'dispatcher'): User
{
    return User::factory()->create(['role' => $role, 'department' => 'Operations']);
}

function dcVehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('DC-####'),
        'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1',
        'department' => 'Operations',
        'brand' => 'Driver',
        'model' => 'Criteria',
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

function dcDriver(Vehicle $vehicle, array $attributes = []): Driver
{
    $driver = Driver::query()->create(array_merge([
        'first_name' => 'Criteria',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('DC-LIC-####'),
        'license_class' => 'Professional',
        'clutch_authorization' => 'MT',
        'license_expiry' => '2028-10-22',
        'medical_certificate_expiry' => '2027-10-22',
        'driving_since' => '2015-01-01',
        'contact_number' => '09170000000',
        'email' => fake()->unique()->safeEmail(),
        'assigned_vehicle_id' => $vehicle->id,
        'status' => 'Available',
    ], $attributes));
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);

    return $driver;
}

function dcReservation(Vehicle $vehicle, Driver $driver, array $attributes = [], ?int $routeMinutes = null): Reservation
{
    $reservation = Reservation::query()->create(array_merge([
        'reservation_number' => fake()->unique()->bothify('DC-RSV-####'),
        'patient_name' => 'Driver Criteria',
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
        'route_number' => fake()->unique()->bothify('DC-ROUTE-####'),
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

function dcPayload(Vehicle $vehicle, Driver $driver, array $overrides = []): array
{
    return array_merge([
        'reservation_number' => fake()->unique()->bothify('DC-NEW-####'), 'patient_name' => null,
        'request_type' => 'staff_transport', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
        'pickup_location' => 'Hospital A', 'destination' => 'Hospital B',
        'schedule_date' => '2026-10-27', 'schedule_time' => '09:00',
        'priority' => 'routine', 'status' => 'Pending', 'contact_number' => '09170000000',
    ], $overrides);
}

/** @return list<string> */
function dcFailureCodes(Reservation $reservation, Vehicle $vehicle, Driver $driver): array
{
    return app(ReservationAssignmentEligibilityService::class)
        ->assessForDispatch($reservation->fresh(), $vehicle->fresh(), $driver->fresh(), requireAssignedPair: true)
        ->failureCodes();
}

/** @return array<string, mixed> */
function dcDriverUpdatePayload(Driver $driver, array $overrides = []): array
{
    return array_merge([
        'first_name' => $driver->first_name,
        'last_name' => $driver->last_name,
        'license_number' => $driver->license_number,
        'license_class' => $driver->license_class,
        'license_expiry' => $driver->license_expiry?->format('Y-m-d'),
        'dl_codes_present' => true,
        'dl_codes' => $driver->dl_codes,
        'clutch_authorization' => $driver->clutch_authorization,
        'contact_number' => $driver->contact_number,
        'email' => $driver->email,
        'status' => $driver->status,
        'assigned_vehicle_id' => $driver->assigned_vehicle_id,
        'medical_certificate_expiry' => $driver->medical_certificate_expiry?->format('Y-m-d'),
        'driving_since' => $driver->driving_since?->format('Y-m-d'),
    ], $overrides);
}

/*
|--------------------------------------------------------------------------
| Medical certificate
|--------------------------------------------------------------------------
*/

it('requires a medical certificate that stays valid through the end of the trip', function (?string $expiry, string $time, ?string $message) {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle, ['medical_certificate_expiry' => $expiry]);

    $response = $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver, ['schedule_time' => $time]));

    if ($message === null) {
        $response->assertCreated();
    } else {
        $response->assertUnprocessable()->assertJsonPath('message', $message);
        expect(Reservation::query()->where('driver_id', $driver->id)->exists())->toBeFalse();
    }
})->with([
    'not recorded' => [null, '09:00', 'Driver has no recorded medical certificate.'],
    'already expired' => ['2026-10-20', '09:00', "Driver's medical certificate expired on 2026-10-20."],
    'expires before the trip' => ['2026-10-26', '09:00', "Driver's medical certificate expires on 2026-10-26, before the trip ends."],
    'valid through the trip day' => ['2026-10-27', '09:00', null],
    'trip crosses midnight past the expiry' => ['2026-10-27', '23:30', "Driver's medical certificate expires on 2026-10-27, before the trip ends."],
]);

it('rechecks the medical certificate at dispatch after the reservation was accepted', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    $reservation = dcReservation($vehicle, $driver);
    $driver->update(['medical_certificate_expiry' => '2026-10-21']);

    $this->actingAs(dcUser())->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', "Driver's medical certificate expired on 2026-10-21.");

    expect(Dispatch::query()->where('reservation_id', $reservation->id)->exists())->toBeFalse();
});

it('applies the medical certificate rule to emergency dispatches without an override', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    $reservation = dcReservation($vehicle, $driver, [
        'priority' => 'emergency', 'schedule_date' => '2026-10-22', 'schedule_time' => '08:00:00',
    ]);
    $driver->update(['medical_certificate_expiry' => null]);

    $response = $this->actingAs(dcUser())
        ->getJson(route('dispatch.candidate-vehicles', $reservation))
        ->assertSuccessful();
    $candidate = collect($response->json('candidates'))->firstWhere('driver_id', $driver->id);

    expect($candidate['pair_selectable'])->toBeFalse()
        ->and(array_column($candidate['eligibility']['failures'], 'message'))->toContain('Driver has no recorded medical certificate.');

    $this->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Driver has no recorded medical certificate.');
    expect(Dispatch::query()->where('reservation_id', $reservation->id)->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Driving experience
|--------------------------------------------------------------------------
*/

it('requires the configured driving experience for ambulance assignments', function (?string $drivingSince, ?string $message) {
    $vehicle = dcVehicle(['vehicle_type' => 'Ambulance']);
    $driver = dcDriver($vehicle, ['driving_since' => $drivingSince]);

    $response = $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver));

    if ($message === null) {
        $response->assertCreated();
    } else {
        $response->assertUnprocessable()->assertJsonPath('message', $message);
    }
})->with([
    'start date not recorded' => [null, "Driver's driving start date is not recorded. Ambulance assignments require at least 2 years of driving experience."],
    'one year at the trip date' => ['2025-01-01', 'Driver has 1 year of driving experience. Ambulance assignments require at least 2 years of driving experience.'],
    'exactly two years at the trip date' => ['2024-10-27', null],
]);

it('does not require driving experience for other vehicle types by default', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle, ['driving_since' => null]);

    $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver))->assertCreated();
});

it('reads the experience requirement from configuration', function () {
    config(['fleet_driver_criteria.minimum_experience_years.by_vehicle_type.Ambulance' => 5]);
    $vehicle = dcVehicle(['vehicle_type' => 'Ambulance']);
    $driver = dcDriver($vehicle, ['driving_since' => '2023-01-01']);

    $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Driver has 3 years of driving experience. Ambulance assignments require at least 5 years of driving experience.');
});

it('derives experience from the driving start date so it grows with time', function () {
    $driver = new Driver(['driving_since' => '2024-11-01']);

    expect($driver->experienceYearsAt(CarbonImmutable::parse('2026-10-31')))->toBe(1)
        ->and($driver->experienceYearsAt(CarbonImmutable::parse('2026-11-01')))->toBe(2)
        ->and($driver->experienceYearsAt(CarbonImmutable::parse('2020-01-01')))->toBe(0)
        ->and((new Driver)->experienceYearsAt(CarbonImmutable::now()))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Workload and rest
|--------------------------------------------------------------------------
*/

it('allows trips up to the duty limit within one duty period', function (string $time) {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    dcReservation(dcVehicle(), $driver, ['schedule_date' => '2026-10-27', 'schedule_time' => '07:00:00'], 480);

    $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver, [
        'schedule_date' => '2026-10-27', 'schedule_time' => $time,
    ]))->assertCreated();
})->with([
    'back to back' => ['15:00'],
    'after a three-hour break' => ['18:00'],
    'before the shift' => ['05:00'],
]);

it('starts a new duty period only after the full rest', function (string $date, string $time, ?string $message) {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    dcReservation(dcVehicle(), $driver, ['schedule_date' => '2026-10-27', 'schedule_time' => '07:00:00'], 600);

    $response = $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver, [
        'schedule_date' => $date, 'schedule_time' => $time,
    ]));

    if ($message === null) {
        $response->assertCreated();
    } else {
        $response->assertUnprocessable()->assertJsonPath('message', $message);
        expect(Reservation::query()->where('driver_id', $driver->id)->count())->toBe(1);
    }
})->with([
    'one-hour break' => ['2026-10-27', '18:00', 'Driver would exceed 10 hours of trips without an 8-hour rest (12 hours in this duty period).'],
    'seven and a half hours of rest' => ['2026-10-28', '00:30', 'Driver would exceed 10 hours of trips without an 8-hour rest (12 hours in this duty period).'],
    'exactly eight hours of rest' => ['2026-10-28', '01:00', null],
    'trip before the shift without rest' => ['2026-10-26', '23:30', 'Driver would exceed 10 hours of trips without an 8-hour rest (12 hours in this duty period).'],
]);

it('counts completed trips with their actual start and completion times', function (string $completedAt, int $status) {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    $earlier = dcReservation(dcVehicle(), $driver, ['schedule_date' => '2026-10-27', 'schedule_time' => '07:00:00', 'status' => 'Completed']);
    Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('DC-DSP-####'),
        'reservation_id' => $earlier->id,
        'dispatch_date' => '2026-10-27',
        'departure_time' => '07:00:00',
        'trip_status' => 'Completed',
        'started_at' => '2026-10-27 06:00:00',
        'completed_at' => $completedAt,
    ]);

    $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver, [
        'schedule_date' => '2026-10-27', 'schedule_time' => '16:00',
    ]))->assertStatus($status);
})->with([
    'nine actual hours plus the new trip' => ['2026-10-27 15:00:00', 422],
    'two actual hours plus the new trip' => ['2026-10-27 08:00:00', 201],
]);

it('extends a running trip to the current time when it overruns its plan', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    $running = dcReservation(dcVehicle(), $driver, ['schedule_date' => '2026-10-21', 'schedule_time' => '22:30:00', 'status' => 'Scheduled']);
    Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('DC-DSP-####'),
        'reservation_id' => $running->id,
        'dispatch_date' => '2026-10-21',
        'departure_time' => '22:30:00',
        'trip_status' => 'En Route',
        'started_at' => '2026-10-21 22:30:00',
    ]);
    $next = dcReservation($vehicle, $driver, ['schedule_date' => '2026-10-22', 'schedule_time' => '09:00:00']);

    expect(dcFailureCodes($next, $vehicle, $driver))->toContain('driver_workload');

    Dispatch::query()->where('reservation_id', $running->id)->update(['started_at' => '2026-10-22 04:00:00']);

    expect(dcFailureCodes($next, $vehicle, $driver))->not->toContain('driver_workload');
});

it('ignores cancelled and rejected trips in the workload', function (string $status) {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    dcReservation(dcVehicle(), $driver, ['schedule_date' => '2026-10-27', 'schedule_time' => '07:00:00', 'status' => $status], 600);

    $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver, [
        'schedule_date' => '2026-10-27', 'schedule_time' => '18:00',
    ]))->assertCreated();
})->with(['Cancelled', 'Rejected']);

it('blocks a single trip longer than the duty limit at dispatch', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    $reservation = dcReservation($vehicle, $driver, ['schedule_date' => '2026-10-27', 'schedule_time' => '07:00:00'], 660);

    $this->actingAs(dcUser())->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Driver would exceed 10 hours of trips without an 8-hour rest (11 hours in this duty period).');

    expect(Dispatch::query()->where('reservation_id', $reservation->id)->exists())->toBeFalse();
});

it('reads the workload limits from configuration', function () {
    config(['fleet_driver_criteria.workload.max_duty_hours' => 12]);
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    dcReservation(dcVehicle(), $driver, ['schedule_date' => '2026-10-27', 'schedule_time' => '07:00:00'], 600);

    $this->actingAs(dcUser())->postJson(route('reservation.store'), dcPayload($vehicle, $driver, [
        'schedule_date' => '2026-10-27', 'schedule_time' => '18:00',
    ]))->assertCreated();
});

/*
|--------------------------------------------------------------------------
| Driver records
|--------------------------------------------------------------------------
*/

it('audits changes to the medical certificate and driving start date', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle, ['medical_certificate_expiry' => '2026-12-31', 'driving_since' => '2020-01-01']);

    $this->actingAs(dcUser('fleet_manager'))->putJson(route('drivers.update', $driver), dcDriverUpdatePayload($driver, [
        'medical_certificate_expiry' => '2027-12-31',
        'driving_since' => '2018-06-01',
    ]))->assertSuccessful();

    $log = AuditLog::query()->where('auditable_type', Driver::class)->where('auditable_id', $driver->id)->latest('id')->firstOrFail();

    expect($driver->fresh()->medical_certificate_expiry->format('Y-m-d'))->toBe('2027-12-31')
        ->and($driver->fresh()->driving_since->format('Y-m-d'))->toBe('2018-06-01')
        ->and($log->old_values)->toMatchArray(['medical_certificate_expiry' => '2026-12-31', 'driving_since' => '2020-01-01'])
        ->and($log->new_values)->toMatchArray(['medical_certificate_expiry' => '2027-12-31', 'driving_since' => '2018-06-01']);
});

it('rejects a driving start date in the future', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);

    $this->actingAs(dcUser('fleet_manager'))
        ->putJson(route('drivers.update', $driver), dcDriverUpdatePayload($driver, ['driving_since' => '2026-10-23']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('driving_since');

    expect($driver->fresh()->driving_since->format('Y-m-d'))->toBe('2015-01-01');
});

it('lists experience derived from the driving start date and the medical certificate expiry', function () {
    $derived = dcDriver(dcVehicle(), ['driving_since' => '2020-03-01', 'medical_certificate_expiry' => '2027-01-15']);
    $legacy = dcDriver(dcVehicle(), ['driving_since' => null, 'experience' => 4]);
    $unrecorded = dcDriver(dcVehicle(), ['driving_since' => null]);

    $drivers = collect($this->actingAs(dcUser('fleet_manager'))->getJson(route('drivers'))->assertSuccessful()->json());

    expect($drivers->firstWhere('id', $derived->id))
        ->toMatchArray(['experience_display' => '6 years (driving since 2020-03-01)', 'medical_certificate_expiry' => '2027-01-15'])
        ->and($drivers->firstWhere('id', $legacy->id)['experience_display'])->toBe('4 years (self-reported; driving start date not recorded)')
        ->and($drivers->firstWhere('id', $unrecorded->id)['experience_display'])->toBe('Not Recorded');
});

it('flags the same workload failure in the bulk candidate comparison as in a single assessment', function () {
    $vehicle = dcVehicle();
    $driver = dcDriver($vehicle);
    $reservation = dcReservation($vehicle, $driver);
    $busyVehicle = dcVehicle();
    $busyDriver = dcDriver($busyVehicle);
    dcReservation(dcVehicle(), $busyDriver, ['schedule_time' => '11:30:00'], 540);

    $response = $this->actingAs(dcUser())
        ->getJson(route('dispatch.candidate-vehicles', $reservation))
        ->assertSuccessful();
    $busy = collect($response->json('candidates'))
        ->first(fn (array $candidate): bool => $candidate['vehicle_id'] === $busyVehicle->id && $candidate['driver_id'] === $busyDriver->id);
    $current = collect($response->json('candidates'))
        ->first(fn (array $candidate): bool => $candidate['vehicle_id'] === $vehicle->id && $candidate['driver_id'] === $driver->id);

    expect(array_column($busy['eligibility']['failures'], 'code'))->toBe(['driver_workload'])
        ->and(dcFailureCodes($reservation, $busyVehicle, $busyDriver))->toBe(['driver_workload'])
        ->and($busy['pair_selectable'])->toBeFalse()
        ->and($current['pair_selectable'])->toBeTrue();
});
