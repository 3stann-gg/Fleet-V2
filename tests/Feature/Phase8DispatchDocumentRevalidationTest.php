<?php

use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Services\DispatchAssignmentService;

/*
| Phase 8A: dispatch creation rejects a vehicle whose registration or insurance has expired. A
| non-Clinical 1 dispatch is revalidated on driver acceptance and trip start through
| revalidateAssignedPair, which must apply the same expiry rule so a document that expires after
| the dispatch was created cannot be accepted or started. An unrecorded registration expiry stays a
| non-blocking information gap, and no other suitability concern is added at these points.
*/

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 11)->setTime(8, 0));
});

function p8dVehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('P8D-####'),
        'vehicle_type' => 'Service Vehicle',
        'vehicle_condition' => 'brand_new',
        'acquisition_date' => '2026-09-01',
        'department' => 'Logistics',
        'brand' => 'Toyota',
        'model' => 'Vios',
        'lto_vehicle_category' => 'M1',
        'capacity' => 4,
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'tank_capacity' => 50,
        'current_fuel' => 30,
        'current_odometer' => 25,
        'transmission_type' => 'automatic',
        'status' => 'Available',
        'readiness_status' => 'ready',
        'registration_expiry' => '2027-06-30',
        'insurance_expiry' => '2027-06-30',
    ], $attributes));
}

function p8dAssignedReservation(Vehicle $vehicle): Reservation
{
    $driver = Driver::query()->create([
        'first_name' => 'Phase',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P8D-LIC-####'),
        'license_class' => 'Professional',
        'clutch_authorization' => 'MT',
        'license_expiry' => '2027-12-31',
        'contact_number' => '09170000000',
        'status' => 'Available',
        'assigned_vehicle_id' => $vehicle->id,
    ]);
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);

    $reservation = Reservation::query()->create([
        'reservation_number' => fake()->unique()->bothify('P8D-RSV-####'),
        'patient_name' => 'Phase Eight Request',
        'request_type' => 'Administrative Trip',
        'pickup_location' => 'Hospital',
        'destination' => 'Clinic',
        'schedule_date' => '2026-12-12',
        'schedule_time' => '09:00:00',
        'priority' => 'Normal',
        'status' => 'Approved',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
    ]);

    return $reservation->fresh();
}

it('rejects acceptance or trip start when the assigned vehicle registration or insurance has expired', function (array $expired, string $message) {
    $vehicle = p8dVehicle();
    $reservation = p8dAssignedReservation($vehicle);

    app(DispatchAssignmentService::class)->revalidateAssignedPair($reservation);

    $vehicle->forceFill($expired)->save();

    expect(fn () => app(DispatchAssignmentService::class)->revalidateAssignedPair($reservation->fresh()))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'registration expired after dispatch' => [['registration_expiry' => '2026-12-10'], 'Registration has expired.'],
    'insurance expired after dispatch' => [['insurance_expiry' => '2026-12-10'], 'Insurance has expired.'],
]);

it('keeps an unrecorded registration expiry and expiring-soon documents non-blocking at acceptance and trip start', function (array $attributes) {
    $reservation = p8dAssignedReservation(p8dVehicle($attributes));

    app(DispatchAssignmentService::class)->revalidateAssignedPair($reservation);

    expect(true)->toBeTrue();
})->with([
    'registration not recorded' => [['registration_expiry' => null]],
    'registration expiring in five days' => [['registration_expiry' => '2026-12-16']],
    'insurance expiring in five days' => [['insurance_expiry' => '2026-12-16']],
]);
