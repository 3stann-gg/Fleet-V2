<?php

use App\Models\AuditLog;
use App\Models\FleetSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function firstSaveProvider(string $id, string $name): array
{
    return ['settings' => ['maintenance' => ['providers' => [[
        'id' => $id, 'name' => $name, 'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true,
    ]]]]];
}

it('creates the first settings record with the fixed key and updates it on every later narrow save', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);

    $this->actingAs($manager)->putJson(route('settings.maintenance-catalog.update'), firstSaveProvider('provider_first', 'First Workshop'))->assertOk();
    $this->actingAs($manager)->putJson(route('settings.fuel-stations.update'), ['settings' => ['fuel' => ['fuelStations' => [
        ['id' => 'station_first', 'name' => 'First Station', 'active' => true],
    ]]]])->assertOk();
    $this->actingAs($manager)->putJson(route('settings.maintenance-catalog.update'), firstSaveProvider('provider_second', 'Second Workshop'))->assertOk();

    $record = FleetSetting::query()->sole();

    expect($record->id)->toBe(FleetSetting::FIRST_RECORD_ID)
        ->and(collect($record->settings['maintenance']['providers'])->pluck('id')->all())->toBe(['provider_first', 'provider_second'])
        ->and(collect($record->settings['fuel']['fuelStations'])->pluck('id')->all())->toBe(['station_first'])
        ->and($record->updated_by)->toBe($manager->id)
        ->and(AuditLog::query()->where('module', 'Settings')->pluck('auditable_id')->unique()->all())->toBe([$record->id]);
});

it('keeps updating the latest record of an existing installation without claiming the first key', function () {
    FleetSetting::query()->insert([
        ['id' => 7, 'settings' => json_encode(['general' => ['organizationName' => 'Older']]), 'created_at' => now(), 'updated_at' => now()],
        ['id' => 9, 'settings' => json_encode(['general' => ['organizationName' => 'Current'], 'fuel' => ['highCostAlert' => 9000]]), 'created_at' => now(), 'updated_at' => now()],
    ]);

    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->putJson(route('settings.maintenance-catalog.update'), firstSaveProvider('provider_existing', 'Existing Workshop'))->assertOk();

    expect(FleetSetting::query()->orderBy('id')->pluck('id')->all())->toBe([7, 9])
        ->and(FleetSetting::query()->find(7)->settings)->toBe(['general' => ['organizationName' => 'Older']])
        ->and(FleetSetting::query()->find(9)->settings['general'])->toBe(['organizationName' => 'Current'])
        ->and(FleetSetting::query()->find(9)->settings['fuel'])->toBe(['highCostAlert' => 9000])
        ->and(collect(FleetSetting::query()->find(9)->settings['maintenance']['providers'])->pluck('id')->all())->toBe(['provider_existing']);
});

it('returns the record another first save already created instead of adding a second one', function () {
    $winner = FleetSetting::query()->create(['settings' => ['fuel' => ['fuelStations' => [['id' => 'station_winner', 'name' => 'Winner', 'active' => true]]]]]);

    $locked = DB::transaction(fn (): FleetSetting => FleetSetting::lockCurrentForUpdate());

    expect($locked->id)->toBe($winner->id)
        ->and($locked->settings)->toBe($winner->settings)
        ->and(FleetSetting::query()->count())->toBe(1);
});

it('does not create a settings record when a refused save fails validation', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->putJson(route('settings.maintenance-catalog.update'), firstSaveProvider('bad id!', 'Invalid Workshop'))
        ->assertUnprocessable();

    expect(FleetSetting::query()->count())->toBe(0);
});
