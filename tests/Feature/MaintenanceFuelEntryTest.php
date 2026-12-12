<?php

use App\Models\ChargingLog;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;

/**
 * Driver-only fields that only roles with drivers.view may receive. Driver notes are checked by
 * value below, because vehicles and fuel records have their own notes field.
 */
const MFE_PERSONAL_FIELDS = ['license_number', 'license_expiry', 'contact_number', 'email', 'address', 'emergency_contact', 'photo', 'user_id', 'experience'];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
});

function mfeVehicle(string $plate, array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => $plate, 'vehicle_type' => 'Service Vehicle', 'vehicle_condition' => 'brand_new',
        'acquisition_date' => '2026-09-01', 'department' => 'Logistics', 'brand' => 'Fuel', 'model' => 'Entry',
        'capacity' => 4, 'powertrain_type' => 'diesel', 'fuel_type' => 'Diesel', 'tank_capacity' => 100,
        'current_fuel' => 10, 'current_odometer' => 1000, 'status' => 'Available', 'readiness_status' => 'ready',
    ], $attributes));
}

function mfeDriver(?Vehicle $vehicle, string $lastName): Driver
{
    return Driver::query()->create([
        'first_name' => 'Fuel', 'last_name' => $lastName, 'license_number' => 'MFE-LIC-'.$lastName,
        'license_class' => 'Professional', 'license_expiry' => '2027-12-31', 'contact_number' => '0917-MFE-'.$lastName,
        'email' => strtolower($lastName).'@mfe.example.test', 'address' => 'MFE secret address '.$lastName,
        'emergency_contact' => 'MFE emergency '.$lastName, 'notes' => 'MFE private note '.$lastName,
        'status' => 'Available', 'assigned_vehicle_id' => $vehicle?->id,
    ]);
}

/** @return array<string, mixed> */
function mfePayload(Vehicle $vehicle, array $overrides = []): array
{
    return array_merge([
        'vehicle_id' => $vehicle->id, 'fuel_type' => 'Diesel', 'fuel_amount' => 20, 'cost_per_liter' => 61.45,
        'odometer' => 1200, 'date' => '2026-12-11', 'refuel_time' => '08:30',
    ], $overrides);
}

function mfeAssertNoPersonalDriverData(string $json): void
{
    foreach (MFE_PERSONAL_FIELDS as $field) {
        expect(str_contains($json, '"'.$field.'"'))->toBeFalse("{$field} serialized");
    }

    foreach (['MFE-LIC-', '0917-MFE-', '@mfe.example.test', 'MFE secret address', 'MFE emergency', 'MFE private note'] as $secret) {
        expect(str_contains($json, $secret))->toBeFalse("{$secret} leaked");
    }
}

it('gives the Maintenance fuel form its vehicles without any driver details', function () {
    $withDriver = mfeVehicle('MFE-1001');
    mfeDriver($withDriver, 'Assigned');
    $withoutDriver = mfeVehicle('MFE-1002');
    $maintenance = User::factory()->create(['role' => 'maintenance']);

    expect($maintenance->hasPermission('fuel.create'))->toBeTrue()
        ->and($maintenance->hasPermission('drivers.view'))->toBeFalse();

    $response = $this->actingAs($maintenance)->getJson('/fleet')->assertOk();
    $vehicles = collect($response->json('vehicles'))->keyBy('plate_number');

    expect($vehicles['MFE-1001']['has_assigned_driver'])->toBeTrue()
        ->and($vehicles['MFE-1001']['drivers'])->toBe([])
        ->and($vehicles['MFE-1001']['driver_name'])->toBeNull()
        ->and($vehicles['MFE-1001']['driver_license'])->toBeNull()
        ->and($vehicles['MFE-1002']['has_assigned_driver'])->toBeFalse();
    mfeAssertNoPersonalDriverData($response->getContent());
    expect(str_contains($response->getContent(), 'Assigned'))->toBeFalse();
});

it('records the vehicle assigned driver when Maintenance submits no driver', function () {
    $vehicle = mfeVehicle('MFE-2001');
    $first = mfeDriver($vehicle, 'First');
    mfeDriver($vehicle, 'Second');

    $response = $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->postJson(route('fuel.store'), mfePayload($vehicle))
        ->assertCreated();

    expect(FuelLog::query()->sole()->driver_id)->toBe($first->id)
        ->and($response->json('fuelLog.driver'))->toBe(['id' => $first->id, 'first_name' => 'Fuel', 'last_name' => 'First']);
    mfeAssertNoPersonalDriverData($response->getContent());
});

it('refuses a fuel record for a vehicle with no assigned driver and records nothing', function () {
    $vehicle = mfeVehicle('MFE-3001');

    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->postJson(route('fuel.store'), mfePayload($vehicle))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The selected vehicle has no assigned driver.');

    expect(FuelLog::query()->count())->toBe(0)
        ->and($vehicle->fresh()->current_fuel)->toEqual(10);
});

it('keeps an explicitly submitted driver as before', function () {
    $vehicle = mfeVehicle('MFE-4001');
    mfeDriver($vehicle, 'Assigned');
    $substitute = mfeDriver(null, 'Substitute');

    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->postJson(route('fuel.store'), mfePayload($vehicle, ['driver_id' => $substitute->id]))
        ->assertCreated();

    expect(FuelLog::query()->sole()->driver_id)->toBe($substitute->id);
});

it('keeps fuel entry closed to roles without fuel.create', function (string $role) {
    $vehicle = mfeVehicle('MFE-5001');
    mfeDriver($vehicle, 'Assigned');

    $this->actingAs(User::factory()->create(['role' => $role]))
        ->postJson(route('fuel.store'), mfePayload($vehicle))
        ->assertForbidden();

    expect(FuelLog::query()->count())->toBe(0);
})->with(['fleet_manager', 'it_admin', 'dispatcher', 'department_head']);

it('never serializes driver personal details in fuel and charging records', function (string $role) {
    $vehicle = mfeVehicle('MFE-6001');
    $driver = mfeDriver($vehicle, 'Listed');
    $fuelLog = FuelLog::query()->create([
        'fuel_number' => 'MFE-FUEL-1', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'fuel_amount' => 5,
        'cost_per_liter' => 60, 'cost' => 300, 'odometer' => 1100, 'date' => '2026-12-10', 'refuel_time' => '08:00:00', 'fuel_type' => 'Diesel',
    ]);
    $user = User::factory()->create(['role' => $role]);

    $list = $this->actingAs($user)->getJson('/fuel-records')->assertOk();
    $record = $this->actingAs($user)->getJson('/fuel-records/'.$fuelLog->id)->assertOk();

    mfeAssertNoPersonalDriverData($list->getContent());
    mfeAssertNoPersonalDriverData($record->getContent());
    expect($list->getContent())->toContain('"first_name":"Fuel"')
        ->and($list->getContent())->toContain('"last_name":"Listed"');
})->with(['maintenance', 'fleet_manager', 'it_admin', 'dispatcher']);

it('returns only the driver name with a new charging record', function () {
    $vehicle = mfeVehicle('MFE-7001', [
        'powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'tank_capacity' => null, 'current_fuel' => 0,
        'current_odometer' => 100, 'battery_capacity_kwh' => 60, 'battery_level_percent' => 20,
    ]);
    $driver = mfeDriver($vehicle, 'Charger');

    $response = $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->postJson(route('charging.store'), [
            'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'charging_date' => '2026-12-11',
            'charging_time' => '10:30', 'battery_before_percent' => 20, 'battery_after_percent' => 80,
            'energy_added_kwh' => 36, 'charging_location' => 'Hospital Motor Pool', 'charging_cost' => 540, 'odometer' => 120,
        ])
        ->assertCreated();

    expect(ChargingLog::query()->count())->toBe(1)
        ->and(array_keys($response->json('chargingLog.driver')))->toBe(['id', 'first_name', 'last_name', 'driver_number']);
    mfeAssertNoPersonalDriverData($response->getContent());
});
