<?php

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\FleetSetting;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;

function fuelStationSettingsPayload(string $id, string $name, bool $active = true): array
{
    return ['settings' => ['fuel' => ['fuelStations' => [['id' => $id, 'name' => $name, 'active' => $active]]]]];
}

it('loads the Settings scripts in order with cache keys from their deployed contents', function () {
    $scripts = ['assets/js/settings/settings-store.js', 'assets/js/settings/settings.js'];
    $versioned = array_map(fn (string $path): string => asset($path).'?v='.hash_file('sha256', public_path($path)), $scripts);

    $response = $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->get(route('settings'))->assertOk()->assertSeeInOrder($versioned, false);
    foreach ($scripts as $script) {
        $response->assertDontSee('src="'.asset($script).'"', false);
    }
});

it('allows only station changes and preserves existing settings, IDs, and station audit history', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $sibling = ['id' => 'station-2', 'name' => 'Other Station', 'active' => false, 'contractType' => 'Contractual'];
    $settings = ['general' => ['organizationName' => 'Original'], 'fuel' => ['requireStation' => true, 'highCostAlert' => 9000, 'fuelStations' => [$sibling]]];
    $record = FleetSetting::create(['settings' => $settings]);
    $this->actingAs($manager)->get(route('settings'))->assertOk()
        ->assertSee('id="addFuelStation"', false)->assertDontSee('id="saveFleetSettings"', false);
    $url = route('settings.fuel-stations.update');
    $this->putJson($url, fuelStationSettingsPayload('station-1', '  Synthetic Station   '))
        ->assertOk()->assertJsonPath('settings.fuel.fuelStations.1.name', 'Synthetic Station')
        ->assertJsonPath('settings.fuel.fuelStations.1.contractType', 'Contractual')->assertJsonMissingPath('settings.fuel.highCostAlert');
    $this->putJson($url, fuelStationSettingsPayload('station-1', 'Renamed Station', false))->assertOk()
        ->assertJsonPath('settings.fuel.fuelStations.1.active', false);
    $this->putJson($url, fuelStationSettingsPayload('station-1', 'Renamed Station', true))->assertOk()
        ->assertJsonPath('settings.fuel.fuelStations.1.active', true);
    $this->putJson($url, fuelStationSettingsPayload('station-1', 'Renamed Station', true))->assertOk();
    $settings['fuel']['fuelStations'][] = ['id' => 'station-1', 'name' => 'Renamed Station', 'contractType' => 'Contractual', 'active' => true];
    expect($record->fresh()->settings)->toBe($settings)->and($record->fresh()->updated_by)->toBe($manager->id);
    $audits = AuditLog::query()->where('module', 'Settings')->orderBy('id')->get();
    expect($audits)->toHaveCount(3)
        ->and($audits[1]->old_values['fuelStation']['name'])->toBe('Synthetic Station')
        ->and($audits[1]->new_values['fuelStation']['active'])->toBeFalse();
});

it('rejects protected fields, duplicate station names, and invalid station values', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));
    $url = route('settings.fuel-stations.update');
    $this->putJson($url, fuelStationSettingsPayload('station-1', 'Synthetic Station'))->assertOk();
    $before = FleetSetting::query()->sole()->settings;
    $this->putJson($url, fuelStationSettingsPayload('station-2', '  synthetic station  '))->assertUnprocessable()
        ->assertJsonValidationErrors('settings.fuel.fuelStations.0.name');
    $payload = fuelStationSettingsPayload('station-1', 'Changed');
    $this->putJson($url, $payload + ['role' => 'it_admin'])->assertForbidden();
    $this->putJson($url, array_replace_recursive($payload, ['settings' => ['general' => ['organizationName' => 'Changed']]]))->assertUnprocessable();
    $this->putJson($url, array_replace_recursive($payload, ['settings' => ['fuel' => ['requireStation' => false]]]))->assertUnprocessable();
    $this->putJson($url, array_replace_recursive($payload, ['settings' => ['fuel' => ['fuelStations' => [['active' => 'inactive']]]]]))->assertUnprocessable();
    $this->putJson($url, array_replace_recursive($payload, ['settings' => ['fuel' => ['fuelStations' => [['contractType' => 'Other']]]]]))->assertUnprocessable();
    $this->putJson(route('settings.update'), $payload)->assertForbidden();
    $this->postJson(route('settings.reset'))->assertForbidden();
    expect(FleetSetting::query()->sole()->settings)->toBe($before);
    expect(AuditLog::query()->where('module', 'Settings')->count())->toBe(1);
});

it('denies station writes to other active roles', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->putJson(route('settings.fuel-stations.update'), fuelStationSettingsPayload('station-1', 'Synthetic Station'))->assertForbidden();
    $this->assertDatabaseCount('fleet_settings', 0);
    if ($role === 'it_admin') {
        $this->get(route('settings'))->assertOk()->assertSee('You can edit General Fleet settings')
            ->assertDontSee('id="addFuelStation"', false);
    }
})->with(['it_admin', 'driver', 'dispatcher', 'finance', 'maintenance', 'department_head']);

it('lets drivers record fuel at an active station and preserves the original station after rename and deactivation', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $driver = User::factory()->create(['role' => 'driver']);
    $vehicle = Vehicle::query()->create([
        'plate_number' => 'STATION-TEST', 'vehicle_type' => 'Service Vehicle', 'brand' => 'Synthetic', 'model' => 'Test',
        'capacity' => 4, 'powertrain_type' => 'gasoline', 'fuel_type' => 'Gasoline', 'status' => 'Available',
        'tank_capacity' => 100, 'current_fuel' => 10, 'current_odometer' => 10,
    ]);
    Driver::query()->create([
        'user_id' => $driver->id, 'assigned_vehicle_id' => $vehicle->id, 'first_name' => 'Synthetic', 'last_name' => 'Driver',
        'license_number' => 'STATION-DRIVER', 'license_class' => 'Professional', 'license_expiry' => '2099-01-01',
        'contact_number' => '09170000000', 'status' => 'Available',
    ]);
    $stationUrl = route('settings.fuel-stations.update');
    $this->actingAs($manager)->putJson($stationUrl, fuelStationSettingsPayload('station-1', 'Original Station'))->assertOk();
    $payload = ['fuel_station' => 'Original Station', 'fuel_amount' => 1, 'cost_per_liter' => 60, 'odometer' => 11,
        'date' => now()->toDateString(), 'refuel_time' => '09:30', 'payment_method' => 'Cash'];
    $this->actingAs($driver)->postJson(route('fuel.store'), $payload)->assertSuccessful();
    $log = FuelLog::query()->sole();
    $this->actingAs($manager)->putJson($stationUrl, fuelStationSettingsPayload('station-1', 'Renamed Station', false))->assertOk();
    $this->actingAs($driver)->postJson(route('fuel.store'), array_replace($payload, ['fuel_station' => 'Renamed Station']))
        ->assertUnprocessable()->assertJsonValidationErrors('fuel_station');
    $this->postJson(route('fuel.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('fuel_station');
    $editor = User::factory()->create(['role' => 'maintenance']);
    $this->actingAs($editor)->putJson(route('fuel.update', $log), array_replace($payload, ['notes' => 'Historical record retained']))
        ->assertSuccessful();
    $this->putJson(route('fuel.update', $log), array_replace($payload, ['fuel_station' => 'Renamed Station']))
        ->assertUnprocessable()->assertJsonValidationErrors('fuel_station');
    expect($log->fresh()->fuel_station)->toBe('Original Station')->and($log->fresh()->notes)->toBe('Historical record retained');
});
