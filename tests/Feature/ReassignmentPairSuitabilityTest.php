<?php

use App\Models\Dispatch;
use App\Models\DispatchReassignment;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
});

function rpsVehicle(string $label, array $overrides = []): Vehicle
{
    return Vehicle::query()->create(array_replace([
        'plate_number' => fake()->unique()->bothify('RPS-####'), 'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1', 'brand' => 'Synthetic', 'model' => $label,
        'capacity' => 4, 'fuel_type' => 'Gasoline', 'powertrain_type' => 'gasoline',
        'tank_capacity' => 50, 'current_fuel' => 40, 'current_odometer' => 100,
        'transmission_type' => 'automatic',
        'registration_expiry' => now()->addYear()->toDateString(),
        'insurance_expiry' => now()->addYear()->toDateString(),
        'status' => 'Available', 'readiness_status' => 'ready',
    ], $overrides));
}

function rpsDriver(string $firstName, Vehicle $vehicle, array $overrides = []): Driver
{
    $driver = Driver::query()->create(array_replace([
        'first_name' => $firstName, 'last_name' => 'Synthetic',
        'license_number' => fake()->unique()->bothify('RPS-LIC-####'), 'license_class' => 'Professional',
        'license_expiry' => now()->addYear()->toDateString(), 'clutch_authorization' => 'AT',
        'contact_number' => '09000000000', 'status' => 'Available', 'assigned_vehicle_id' => $vehicle->id,
    ], $overrides));
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);

    return $driver;
}

function rpsReservation(User $requester, Vehicle $vehicle, Driver $driver, string $status = 'Approved'): Reservation
{
    return Reservation::query()->create([
        'reservation_number' => fake()->unique()->bothify('RPS-RSV-####'), 'requested_by' => $requester->id,
        'request_type' => 'Administrative Trip', 'department' => 'Synthetic Operations',
        'pickup_location' => 'Synthetic Origin', 'destination' => 'Synthetic Destination',
        'schedule_date' => now()->addDay()->toDateString(), 'schedule_time' => '09:00:00',
        'priority' => 'Normal', 'status' => $status, 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);
}

/**
 * One pending dispatch with a requested reassignment, and replacement pairs covering each
 * mandatory blocker beside one fully eligible pair.
 *
 * @return array<string, mixed>
 */
function rpsScenario(): array
{
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $currentVehicle = rpsVehicle('Current');
    $currentDriver = rpsDriver('Current', $currentVehicle);
    $reservation = rpsReservation($dispatcher, $currentVehicle, $currentDriver);
    $dispatch = Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('RPS-DSP-####'), 'reservation_id' => $reservation->id,
        'dispatch_date' => $reservation->schedule_date, 'departure_time' => '09:00:00', 'trip_status' => 'Pending',
    ]);
    $reassignment = DispatchReassignment::query()->create([
        'dispatch_id' => $dispatch->id, 'requested_by' => $dispatcher->id, 'reason' => 'Synthetic driver unwell',
        'status' => 'Requested', 'original_vehicle_id' => $currentVehicle->id, 'original_driver_id' => $currentDriver->id,
    ]);

    $validVehicle = rpsVehicle('Valid');
    $eligibleDriver = rpsDriver('Eligible', $validVehicle);
    $expiredLicenceDriver = rpsDriver('ExpiredLicence', $validVehicle, ['license_expiry' => now()->subDay()->toDateString()]);
    $expiredRegistrationVehicle = rpsVehicle('ExpiredRegistration', ['registration_expiry' => now()->subDay()->toDateString()]);
    $registrationDriver = rpsDriver('RegistrationPair', $expiredRegistrationVehicle);
    $expiredInsuranceVehicle = rpsVehicle('ExpiredInsurance', ['insurance_expiry' => now()->subDay()->toDateString()]);
    $insuranceDriver = rpsDriver('InsurancePair', $expiredInsuranceVehicle);
    $busyVehicle = rpsVehicle('Busy');
    $busyDriver = rpsDriver('Busy', $busyVehicle);
    rpsReservation($dispatcher, $busyVehicle, $busyDriver);

    return compact(
        'dispatcher', 'reassignment', 'validVehicle', 'eligibleDriver', 'expiredLicenceDriver',
        'expiredRegistrationVehicle', 'registrationDriver', 'expiredInsuranceVehicle', 'insuranceDriver',
        'busyVehicle', 'busyDriver',
    );
}

/** @return array<string, mixed> */
function rpsPair(array $pairs, int $vehicleId, int $driverId): array
{
    return collect($pairs)->first(
        fn (array $pair): bool => $pair['vehicle_id'] === $vehicleId && $pair['driver_id'] === $driverId
    ) ?? throw new RuntimeException('Pair not listed.');
}

it('marks only pairs that pass the final approval checks as selectable', function () {
    $s = rpsScenario();

    $pairs = $this->actingAs($s['dispatcher'])
        ->getJson(route('dispatch.reassignments.available-pairs', $s['reassignment']))
        ->assertOk()
        ->json('pairs');

    $eligible = rpsPair($pairs, $s['validVehicle']->id, $s['eligibleDriver']->id);
    expect($eligible['pair_selectable'])->toBeTrue()
        ->and($eligible['unavailable_reasons'])->toBe([])
        ->and($eligible['pair_label'])->toBe('Suitable')
        ->and($eligible['driver_advisory']['label'])->toBe('Qualified');

    $expiredLicence = rpsPair($pairs, $s['validVehicle']->id, $s['expiredLicenceDriver']->id);
    expect($expiredLicence['pair_selectable'])->toBeFalse()
        ->and($expiredLicence['driver_advisory']['label'])->not->toBe('Qualified')
        ->and($expiredLicence['driver_advisory']['state'])->toBe('blocking')
        ->and(collect($expiredLicence['eligibility']['failures'])->pluck('code'))->toContain('license_expiry')
        ->and(implode(' ', $expiredLicence['unavailable_reasons']))->toContain('icense');

    $registration = rpsPair($pairs, $s['expiredRegistrationVehicle']->id, $s['registrationDriver']->id);
    expect($registration['pair_selectable'])->toBeFalse()
        ->and($registration['registration']['impact'])->toBe('blocking')
        ->and($registration['unavailable_reasons'])->toContain('Registration has expired.');

    $insurance = rpsPair($pairs, $s['expiredInsuranceVehicle']->id, $s['insuranceDriver']->id);
    expect($insurance['pair_selectable'])->toBeFalse()
        ->and($insurance['insurance']['impact'])->toBe('blocking');

    $busy = rpsPair($pairs, $s['busyVehicle']->id, $s['busyDriver']->id);
    expect($busy['pair_selectable'])->toBeFalse()
        ->and($busy['eligibility']['eligible'])->toBeFalse();

    expect(collect($pairs)->where('pair_selectable', false)->every(
        fn (array $pair): bool => $pair['unavailable_reasons'] !== [] && $pair['pair_label'] === 'Not Eligible'
    ))->toBeTrue();
});

it('lists selectable pairs first without dropping ineligible ones', function () {
    $s = rpsScenario();

    $pairs = collect($this->actingAs($s['dispatcher'])
        ->getJson(route('dispatch.reassignments.available-pairs', $s['reassignment']))
        ->json('pairs'));

    $firstUnselectable = $pairs->search(fn (array $pair): bool => $pair['pair_selectable'] === false);
    $lastSelectable = $pairs->keys()->filter(fn (int $key): bool => $pairs[$key]['pair_selectable'] === true)->last();

    expect($pairs)->toHaveCount(5)
        ->and($lastSelectable)->toBeLessThan($firstUnselectable);
});

it('agrees with final approval for every listed pair', function (string $vehicleKey, string $driverKey, int $status) {
    $s = rpsScenario();

    $this->actingAs($s['dispatcher'])
        ->postJson(route('dispatch.reassignments.approve', $s['reassignment']), [
            'new_vehicle_id' => $s[$vehicleKey]->id,
            'new_driver_id' => $s[$driverKey]->id,
            'review_notes' => 'Synthetic review',
        ])
        ->assertStatus($status);
})->with([
    'eligible pair is approved' => ['validVehicle', 'eligibleDriver', 200],
    'expired licence is still rejected' => ['validVehicle', 'expiredLicenceDriver', 422],
    'expired registration is still rejected' => ['expiredRegistrationVehicle', 'registrationDriver', 422],
    'expired insurance is still rejected' => ['expiredInsuranceVehicle', 'insuranceDriver', 422],
]);
