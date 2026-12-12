<?php

use App\Models\FleetSetting;
use App\Models\User;

/**
 * R-49: every signed-in role reads /settings/data because the vehicle, driver, reservation,
 * dispatch, route, maintenance, fuel and cost forms use their own section of it. The document
 * holds operational preferences and catalogs only; these tests keep the response to that.
 */
function settingsDataDocument(): array
{
    return [
        'general' => ['organizationName' => 'Synthetic Hospital', 'fleetUnitName' => 'Fleet Unit'],
        'vehicles' => ['requirePlateNumber' => true],
        'maintenance' => ['providers' => [['id' => 'provider_a', 'name' => 'A Workshop', 'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true]]],
        'fuel' => ['fuelStations' => [['id' => 'station_a', 'name' => 'A Station', 'contractType' => 'Contractual', 'active' => true]]],
        'notifications' => ['maintenanceDue' => true],
    ];
}

it('returns only the settings document and its timestamp to every role, never the editor', function (string $role) {
    $editor = User::factory()->create(['role' => 'fleet_manager']);
    FleetSetting::query()->create(['settings' => settingsDataDocument(), 'updated_by' => $editor->id]);

    $response = $this->actingAs(User::factory()->create(['role' => $role]))->getJson(route('settings.data'))->assertOk();

    expect(array_keys($response->json()))->toBe(['settings', 'updated_at'])
        ->and($response->json('settings'))->toBe(settingsDataDocument())
        ->and($response->getContent())->not->toContain($editor->email)
        ->and($response->getContent())->not->toContain('updated_by');
})->with(['it_admin', 'fleet_manager', 'dispatcher', 'maintenance', 'department_head', 'driver']);

it('stores only operational settings sections through the narrow settings endpoints', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);

    $this->actingAs($manager)->putJson(route('settings.maintenance-catalog.update'), ['settings' => ['maintenance' => ['providers' => [[
        'id' => 'provider_b', 'name' => 'B Workshop', 'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true,
    ]]]]])->assertOk();
    $this->actingAs($manager)->putJson(route('settings.fuel-stations.update'), ['settings' => ['fuel' => ['fuelStations' => [
        ['id' => 'station_b', 'name' => 'B Station', 'active' => true],
    ]]]])->assertOk();

    expect(array_keys(FleetSetting::query()->sole()->settings))->toEqualCanonicalizing(['maintenance', 'fuel']);
});

it('refuses the settings document to guests', function () {
    $this->getJson(route('settings.data'))->assertUnauthorized();
});
