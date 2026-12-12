<?php

use App\Models\AuditLog;
use App\Models\FleetSetting;
use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use App\Services\MaintenanceCatalogService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;

/** @return array<string, mixed> */
function r42ServiceType(string $id, string $name, float|int $cost = 0, bool $active = true): array
{
    return ['settings' => ['maintenance' => ['serviceTypes' => [['id' => $id, 'name' => $name, 'defaultCost' => $cost, 'active' => $active]]]]];
}

/** @return array<string, mixed> */
function r42Provider(string $id, string $name, string $type = 'Workshop', string $contract = 'Contractual', bool $active = true): array
{
    return ['settings' => ['maintenance' => ['providers' => [['id' => $id, 'name' => $name, 'type' => $type, 'contractType' => $contract, 'active' => $active]]]]];
}

function r42Vehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('R42-####'),
        'vehicle_type' => 'Service Vehicle',
        'vehicle_condition' => 'brand_new',
        'acquisition_date' => '2026-09-01',
        'department' => 'Operations',
        'brand' => 'Catalog',
        'model' => 'Vehicle',
        'purchase_date' => '2026-09-01',
        'capacity' => 4,
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'tank_capacity' => 50,
        'current_fuel' => 30,
        'current_odometer' => 1200,
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $attributes));
}

/** @return array<string, mixed> */
function r42WorkOrder(Vehicle $vehicle, string $serviceType, string $technician, array $attributes = []): array
{
    return array_merge([
        'request_type' => 'Normal',
        'vehicle_id' => $vehicle->id,
        'maintenance_type' => $serviceType,
        'description' => 'Synthetic catalog work order',
        'maintenance_date' => now()->toDateString(),
        'technician' => $technician,
        'priority' => 'Normal',
        'odometer' => (int) $vehicle->current_odometer,
        'cost' => 100,
    ], $attributes);
}

/** @return array<string, mixed> */
function r42FullSettings(): array
{
    return [
        'general' => ['organizationName' => 'Synthetic Hospital', 'defaultRowsPerPage' => 10],
        'regional' => ['currencySymbol' => '₱'],
        'vehicles' => ['defaultStatus' => 'Available'],
        'maintenance' => [
            'requireCost' => true,
            'overdueWarnDays' => 5,
            'defaultType' => 'Preventive Maintenance',
            'serviceTypes' => [['id' => 'preventive_maintenance', 'name' => 'Preventive Maintenance', 'defaultCost' => 0, 'active' => true]],
            'providers' => [['id' => 'provider_1', 'name' => 'North Workshop', 'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true, 'legacyNote' => 'kept']],
        ],
        'fuel' => ['requireStation' => true, 'fuelStations' => [['id' => 'station-1', 'name' => 'Synthetic Station', 'contractType' => 'Contractual', 'active' => true]]],
        'notifications' => ['maintenanceDue' => true],
        'appearance' => ['compactTables' => false],
    ];
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 09:00:00', 'Asia/Manila'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('grants the catalog permission only to Fleet Manager and changes no other assignment', function () {
    $permissions = config('fleet_rbac.permissions');

    foreach ($permissions as $role => $granted) {
        expect(in_array('settings.maintenance_catalog.update', $granted, true))->toBe($role === 'fleet_manager')
            ->and($granted)->not->toContain('settings.update')
            ->and(Gate::forUser(User::factory()->make(['role' => $role]))->allows('settings.maintenance_catalog.update'))->toBe($role === 'fleet_manager');
    }

    expect(array_values(array_filter($permissions['maintenance'], fn (string $permission): bool => ! str_ends_with($permission, '.view'))))
        ->toEqualCanonicalizing(['vehicles.update', 'battery_health.update', 'sanitation.create', 'sanitation.update', 'maintenance.create',
            'maintenance.update', 'maintenance.archive', 'fuel.create', 'fuel.update', 'charging.create', 'reports.export'])
        ->and($permissions['maintenance'])->not->toContain('drivers.view')
        ->and($permissions['it_admin'])->toContain('settings.general.update')
        ->and(config('fleet_rbac.modules.settings'))->toBe([
            'fleet_manager' => 'view', 'dispatcher' => 'none', 'driver' => 'none',
            'department_head' => 'none', 'maintenance' => 'none', 'it_admin' => 'view',
        ]);
});

it('refuses catalog writes from every other role', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->putJson(route('settings.maintenance-catalog.update'), r42Provider('provider_1', 'North Workshop'))
        ->assertForbidden();

    $this->assertDatabaseCount('fleet_settings', 0);
    expect(AuditLog::query()->where('module', 'Settings')->count())->toBe(0);
})->with(['it_admin', 'dispatcher', 'driver', 'maintenance', 'department_head', 'finance']);

it('rejects unauthenticated catalog writes', function () {
    $this->putJson(route('settings.maintenance-catalog.update'), r42Provider('provider_1', 'North Workshop'))->assertUnauthorized();

    $this->assertDatabaseCount('fleet_settings', 0);
});

it('keeps the full settings update unavailable to Fleet Manager', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));

    $this->putJson(route('settings.update'), ['settings' => r42FullSettings()])->assertForbidden();
    $this->postJson(route('settings.reset'))->assertForbidden();
    $this->assertDatabaseCount('fleet_settings', 0);
});

it('lets Fleet Manager add, edit, deactivate and reactivate entries with accurate audit records', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $url = route('settings.maintenance-catalog.update');
    $this->actingAs($manager);

    $this->putJson($url, r42ServiceType('service_aircon', '  Aircon   Service ', 1500.5))->assertOk()
        ->assertJsonPath('settings.maintenance.serviceTypes.8', ['id' => 'service_aircon', 'name' => 'Aircon Service', 'defaultCost' => 1500.5, 'active' => true]);
    $this->putJson($url, r42Provider('provider_north', 'North Workshop', 'Workshop', 'Contractual'))->assertOk()
        ->assertJsonPath('settings.maintenance.providers.0.name', 'North Workshop');
    $this->putJson($url, r42Provider('provider_north', 'North Workshop Annex', 'Workshop', 'In-house'))->assertOk();
    $this->putJson($url, r42Provider('provider_north', 'North Workshop Annex', 'Workshop', 'In-house', false))->assertOk();
    $this->putJson($url, r42Provider('provider_north', 'North Workshop Annex', 'Workshop', 'In-house', true))->assertOk();
    $this->putJson($url, r42Provider('provider_north', 'North Workshop Annex', 'Workshop', 'In-house', true))->assertOk();

    $catalog = FleetSetting::query()->sole()->settings['maintenance'];
    expect($catalog['serviceTypes'])->toHaveCount(9)
        ->and(array_column($catalog['serviceTypes'], 'name'))->toContain('Preventive Maintenance', 'Inspection', 'Aircon Service')
        ->and($catalog['providers'])->toBe([['id' => 'provider_north', 'name' => 'North Workshop Annex', 'type' => 'Workshop', 'contractType' => 'In-house', 'active' => true]])
        ->and(FleetSetting::query()->sole()->updated_by)->toBe($manager->id);

    $audits = AuditLog::query()->where('module', 'Settings')->orderBy('id')->get();
    expect($audits->pluck('description')->all())->toBe([
        'Added a maintenance service type.',
        'Added a maintenance technician or workshop.',
        'Updated a maintenance technician or workshop.',
        'Deactivated a maintenance technician or workshop.',
        'Reactivated a maintenance technician or workshop.',
    ])
        ->and($audits->pluck('user_id')->unique()->all())->toBe([$manager->id])
        ->and($audits->pluck('user_role')->unique()->all())->toBe(['fleet_manager'])
        ->and($audits[0]->old_values)->toBe(['maintenanceServiceType' => null])
        ->and($audits[0]->new_values['maintenanceServiceType']['name'])->toBe('Aircon Service')
        ->and($audits[2]->old_values)->toBe(['maintenanceProvider' => ['id' => 'provider_north', 'name' => 'North Workshop', 'contractType' => 'Contractual']])
        ->and($audits[2]->new_values)->toBe(['maintenanceProvider' => ['id' => 'provider_north', 'name' => 'North Workshop Annex', 'contractType' => 'In-house']])
        ->and($audits[3]->new_values)->toBe(['maintenanceProvider' => ['id' => 'provider_north', 'active' => false]])
        ->and(json_encode($audits->pluck('new_values')->all()))->not->toContain('organizationName', 'fuelStations', 'Synthetic Station');
});

it('starts from the built-in service types and never invents a technician or workshop', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->putJson(route('settings.maintenance-catalog.update'), r42ServiceType('service_aircon', 'Aircon Service'))->assertOk();

    $catalog = FleetSetting::query()->sole()->settings['maintenance'];
    expect(array_slice($catalog['serviceTypes'], 0, 8))->toBe(MaintenanceCatalogService::BUILT_IN_SERVICE_TYPES)
        ->and($catalog['providers'])->toBe([]);
});

it('rejects duplicate, invalid and oversized catalog entries', function (array $payload, string $field) {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));
    $url = route('settings.maintenance-catalog.update');
    $this->putJson($url, r42Provider('provider_north', 'North Workshop'))->assertOk();
    $before = FleetSetting::query()->sole()->settings;

    $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(FleetSetting::query()->sole()->settings)->toBe($before)
        ->and(AuditLog::query()->where('module', 'Settings')->count())->toBe(1);
})->with([
    'duplicate provider name' => [r42Provider('provider_other', '  north   workshop '), 'settings.maintenance.providers.0.name'],
    'duplicate built-in service name' => [r42ServiceType('service_copy', 'preventive maintenance'), 'settings.maintenance.serviceTypes.0.name'],
    'blank name' => [r42Provider('provider_blank', '   '), 'settings.maintenance.providers.0.name'],
    'name too long' => [r42Provider('provider_long', str_repeat('A', 121)), 'settings.maintenance.providers.0.name'],
    'service name too long' => [r42ServiceType('service_long', str_repeat('A', 101)), 'settings.maintenance.serviceTypes.0.name'],
    'control character' => [r42Provider('provider_ctrl', "North\nWorkshop"), 'settings.maintenance.providers.0.name'],
    'unsafe id' => [r42Provider('provider "x"', 'Quoted Workshop'), 'settings.maintenance.providers.0.id'],
    'id too long' => [r42Provider(str_repeat('a', 161), 'Long Id Workshop'), 'settings.maintenance.providers.0.id'],
    'unknown provider type' => [r42Provider('provider_type', 'Typed Workshop', 'Garage'), 'settings.maintenance.providers.0.type'],
    'unknown contract type' => [r42Provider('provider_contract', 'Contract Workshop', 'Workshop', 'Freelance'), 'settings.maintenance.providers.0.contractType'],
    'non-boolean active' => [array_replace_recursive(r42Provider('provider_flag', 'Flag Workshop'), ['settings' => ['maintenance' => ['providers' => [['active' => 'inactive']]]]]), 'settings.maintenance.providers.0.active'],
    'negative cost' => [r42ServiceType('service_neg', 'Negative Service', -1), 'settings.maintenance.serviceTypes.0.defaultCost'],
    'excessive cost' => [r42ServiceType('service_big', 'Big Service', 1000000.01), 'settings.maintenance.serviceTypes.0.defaultCost'],
    'two entries at once' => [['settings' => ['maintenance' => ['providers' => [
        ['id' => 'provider_a', 'name' => 'A', 'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true],
        ['id' => 'provider_b', 'name' => 'B', 'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true],
    ]]]], 'settings.maintenance.providers'],
    'both lists at once' => [['settings' => ['maintenance' => r42Provider('provider_c', 'C')['settings']['maintenance'] + r42ServiceType('service_c', 'C')['settings']['maintenance']]], 'settings.maintenance'],
    'empty catalog' => [['settings' => ['maintenance' => []]], 'settings.maintenance'],
]);

it('caps each catalog list without blocking edits to existing entries', function () {
    $providers = array_map(fn (int $index): array => ['id' => "provider_{$index}", 'name' => "Workshop {$index}", 'type' => 'Workshop', 'contractType' => 'Contractual', 'active' => true], range(1, MaintenanceCatalogService::MAX_ENTRIES));
    FleetSetting::query()->create(['settings' => ['maintenance' => ['providers' => $providers]]]);
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));
    $url = route('settings.maintenance-catalog.update');

    $this->putJson($url, r42Provider('provider_extra', 'Extra Workshop'))->assertUnprocessable()
        ->assertJsonValidationErrors('settings.maintenance.providers.0.id');
    $this->putJson($url, r42Provider('provider_1', 'Workshop 1', 'Workshop', 'Contractual', false))->assertOk();

    expect(FleetSetting::query()->sole()->settings['maintenance']['providers'])->toHaveCount(MaintenanceCatalogService::MAX_ENTRIES);
});

it('refuses unrelated settings and extra fields without changing anything', function (array $payload, int $status) {
    $record = FleetSetting::query()->create(['settings' => r42FullSettings()]);
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->putJson(route('settings.maintenance-catalog.update'), $payload)->assertStatus($status);

    expect($record->fresh()->settings)->toBe(r42FullSettings())
        ->and(AuditLog::query()->where('module', 'Settings')->count())->toBe(0);
})->with([
    'role escalation field' => [r42Provider('provider_x', 'X Workshop') + ['role' => 'it_admin'], 403],
    'general settings' => [array_replace_recursive(r42Provider('provider_x', 'X Workshop'), ['settings' => ['general' => ['organizationName' => 'Changed']]]), 422],
    'fuel stations' => [array_replace_recursive(r42Provider('provider_x', 'X Workshop'), ['settings' => ['fuel' => ['fuelStations' => []]]]), 422],
    'notification settings' => [array_replace_recursive(r42Provider('provider_x', 'X Workshop'), ['settings' => ['notifications' => ['maintenanceDue' => false]]]), 422],
    'integration settings' => [array_replace_recursive(r42Provider('provider_x', 'X Workshop'), ['settings' => ['integrations' => ['finance' => ['enabled' => true]]]]), 422],
    'authentication settings' => [array_replace_recursive(r42Provider('provider_x', 'X Workshop'), ['settings' => ['auth' => ['twoFactor' => false]]]), 422],
    'maintenance preferences' => [array_replace_recursive(r42Provider('provider_x', 'X Workshop'), ['settings' => ['maintenance' => ['requireCost' => false]]]), 422],
    'whole settings document' => [['settings' => r42FullSettings()], 422],
    'extra provider field' => [array_replace_recursive(r42Provider('provider_x', 'X Workshop'), ['settings' => ['maintenance' => ['providers' => [['display' => 'Forged — Workshop — Contractual']]]]]), 422],
    'extra service field' => [array_replace_recursive(r42ServiceType('service_x', 'X Service'), ['settings' => ['maintenance' => ['serviceTypes' => [['category' => 'Inspection']]]]]), 422],
]);

it('preserves every unrelated setting and unknown entry fields when the catalog changes', function () {
    $record = FleetSetting::query()->create(['settings' => r42FullSettings()]);
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));

    $this->putJson(route('settings.maintenance-catalog.update'), r42Provider('provider_1', 'North Workshop', 'Workshop', 'Contractual', false))->assertOk();
    $this->putJson(route('settings.maintenance-catalog.update'), r42ServiceType('service_aircon', 'Aircon Service', 500))->assertOk();

    $expected = r42FullSettings();
    $expected['maintenance']['providers'][0]['active'] = false;
    $expected['maintenance']['serviceTypes'][] = ['id' => 'service_aircon', 'name' => 'Aircon Service', 'defaultCost' => 500, 'active' => true];
    expect($record->fresh()->settings)->toBe($expected)
        ->and(FleetSetting::query()->count())->toBe(1);
});

it('keeps rule-bound service types named, and Preventive Maintenance and Inspection active', function (string $id, string $newName, bool $active, string $field) {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));

    $this->putJson(route('settings.maintenance-catalog.update'), r42ServiceType($id, $newName, 0, $active))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('fleet_settings', 0);
})->with([
    'rename Preventive Maintenance' => ['preventive_maintenance', 'Routine Service', true, 'settings.maintenance.serviceTypes.0.name'],
    'rename Oil Change' => ['oil_change', 'Lubrication', true, 'settings.maintenance.serviceTypes.0.name'],
    'deactivate Preventive Maintenance' => ['preventive_maintenance', 'Preventive Maintenance', false, 'settings.maintenance.serviceTypes.0.active'],
    'deactivate Inspection' => ['inspection', 'Inspection', false, 'settings.maintenance.serviceTypes.0.active'],
]);

it('allows built-in entries to change cost, and other built-ins to be deactivated', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));
    $url = route('settings.maintenance-catalog.update');

    $this->putJson($url, r42ServiceType('preventive_maintenance', 'Preventive Maintenance', 750))->assertOk();
    $this->putJson($url, r42ServiceType('tire_service', 'Tire Service', 0, false))->assertOk();

    $types = collect(FleetSetting::query()->sole()->settings['maintenance']['serviceTypes'])->keyBy('id');
    expect($types['preventive_maintenance']['defaultCost'])->toBe(750)
        ->and($types['tire_service']['active'])->toBeFalse();
});

it('lets a fresh installation become operational only through the authorized catalog workflow', function () {
    $vehicle = r42Vehicle();
    $maintenanceUser = User::factory()->create(['role' => 'maintenance']);
    $display = 'North Workshop — Workshop — Contractual';

    $this->actingAs($maintenanceUser)
        ->postJson(route('maintenance.store'), r42WorkOrder($vehicle, 'Preventive Maintenance', $display))
        ->assertUnprocessable()->assertJsonValidationErrors('technician');
    $this->actingAs($maintenanceUser)
        ->putJson(route('settings.maintenance-catalog.update'), r42Provider('provider_north', 'North Workshop'))->assertForbidden();
    expect(Maintenance::query()->count())->toBe(0);

    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->putJson(route('settings.maintenance-catalog.update'), r42Provider('provider_north', 'North Workshop'))->assertOk();
    $this->putJson(route('settings.maintenance-catalog.update'), r42ServiceType('service_aircon', 'Aircon Service', 1200))->assertOk();

    $created = $this->actingAs($maintenanceUser)
        ->postJson(route('maintenance.store'), r42WorkOrder($vehicle, 'Aircon Service', $display))
        ->assertCreated()->json('maintenance');
    $maintenance = Maintenance::query()->findOrFail($created['id']);

    $this->postJson(route('maintenance.transition', $maintenance), ['status' => 'In Progress'])->assertOk();
    $this->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])->assertOk();

    expect($maintenance->fresh()->only(['maintenance_type', 'technician', 'status']))
        ->toBe(['maintenance_type' => 'Aircon Service', 'technician' => $display, 'status' => 'Completed'])
        ->and($vehicle->fresh()->status)->toBe('Available');
});

it('excludes deactivated entries from new work orders while history stays readable and completable', function () {
    $vehicle = r42Vehicle();
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $maintenanceUser = User::factory()->create(['role' => 'maintenance']);
    $url = route('settings.maintenance-catalog.update');
    $display = 'North Workshop — Workshop — Contractual';

    $this->actingAs($manager)->putJson($url, r42Provider('provider_north', 'North Workshop'))->assertOk();
    $this->putJson($url, r42Provider('provider_south', 'South Technician', 'Technician', 'In-house'))->assertOk();
    $this->putJson($url, r42ServiceType('service_aircon', 'Aircon Service'))->assertOk();

    $existingId = $this->actingAs($maintenanceUser)
        ->postJson(route('maintenance.store'), r42WorkOrder($vehicle, 'Aircon Service', $display))->assertCreated()->json('maintenance.id');
    $existing = Maintenance::query()->findOrFail($existingId);
    $this->postJson(route('maintenance.transition', $existing), ['status' => 'In Progress'])->assertOk();
    $before = $existing->fresh()->only(['maintenance_type', 'technician', 'description', 'cost']);

    $this->actingAs($manager)->putJson($url, r42Provider('provider_north', 'North Workshop', 'Workshop', 'Contractual', false))->assertOk();
    $this->putJson($url, r42ServiceType('service_aircon', 'Aircon Service', 0, false))->assertOk();
    $this->putJson($url, r42Provider('provider_south', 'South Technician Renamed', 'Technician', 'In-house'))->assertOk();

    $otherVehicle = r42Vehicle();
    $this->actingAs($maintenanceUser)
        ->postJson(route('maintenance.store'), r42WorkOrder($otherVehicle, 'Preventive Maintenance', $display))
        ->assertUnprocessable()->assertJsonValidationErrors('technician');
    $this->postJson(route('maintenance.store'), r42WorkOrder($otherVehicle, 'Aircon Service', 'South Technician Renamed — Technician — In-house'))
        ->assertUnprocessable()->assertJsonValidationErrors('maintenance_type');
    $this->postJson(route('maintenance.store'), r42WorkOrder($otherVehicle, 'Preventive Maintenance', 'South Technician — Technician — In-house'))
        ->assertUnprocessable()->assertJsonValidationErrors('technician');
    $this->postJson(route('maintenance.store'), r42WorkOrder($otherVehicle, 'Preventive Maintenance', 'Forged Garage — Workshop — Contractual'))
        ->assertUnprocessable()->assertJsonValidationErrors('technician');
    $this->postJson(route('maintenance.store'), r42WorkOrder($otherVehicle, 'Preventive Maintenance', 'South Technician Renamed — Technician — In-house'))
        ->assertCreated();

    $this->getJson(route('maintenance.show', $existing))->assertOk()
        ->assertJsonPath('maintenance.maintenance_type', 'Aircon Service')
        ->assertJsonPath('maintenance.technician', $display);
    expect($existing->fresh()->only(['maintenance_type', 'technician', 'description', 'cost']))->toBe($before);

    $this->postJson(route('maintenance.transition', $existing), ['status' => 'Completed'])->assertOk();
    expect($existing->fresh()->status)->toBe('Completed')
        ->and($existing->fresh()->technician)->toBe($display);
});

it('still advances a linked maintenance plan and weekly recurrence after catalog changes', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));
    $url = route('settings.maintenance-catalog.update');
    $this->putJson($url, r42Provider('provider_north', 'North Workshop'))->assertOk();
    $this->putJson($url, r42Provider('provider_south', 'South Technician', 'Technician', 'In-house'))->assertOk();
    $this->putJson($url, r42Provider('provider_north', 'North Workshop', 'Workshop', 'Contractual', false))->assertOk();

    $vehicle = r42Vehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'current_odometer' => 6150]);
    $plan = VehicleMaintenancePlan::query()->create([
        'vehicle_id' => $vehicle->id, 'plan_type' => 'periodic', 'status' => 'active', 'vehicle_condition' => 'brand_new',
        'time_interval_value' => 6, 'time_interval_unit' => 'months', 'mileage_interval_km' => 5000,
        'basis_source' => 'authorized_personnel', 'basis_reference' => 'Assessment R42-1', 'anchor_date' => '2026-09-01', 'anchor_odometer' => 1000,
    ]);
    $linked = Maintenance::query()->create([
        'maintenance_number' => 'R42-MNT-0001', 'vehicle_id' => $vehicle->id, 'vehicle_maintenance_plan_id' => $plan->id,
        'request_type' => 'Normal', 'maintenance_type' => 'Preventive Maintenance', 'description' => 'Plan service',
        'maintenance_date' => '2026-12-14', 'technician' => 'North Workshop — Workshop — Contractual', 'priority' => 'Normal',
        'odometer' => 6100, 'cost' => 100, 'status' => 'In Progress',
    ]);
    $recurring = Maintenance::query()->create([
        'maintenance_number' => 'R42-MNT-0002', 'vehicle_id' => r42Vehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance'])->id,
        'request_type' => 'Normal', 'maintenance_type' => 'Preventive Maintenance', 'description' => 'Weekly service',
        'maintenance_date' => '2026-12-14', 'technician' => 'North Workshop — Workshop — Contractual', 'priority' => 'Normal',
        'odometer' => 1200, 'cost' => 100, 'status' => 'In Progress',
        'recurrence_frequency' => 'weekly', 'recurrence_interval' => 1, 'recurrence_preserve_month_end' => false,
    ]);

    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->postJson(route('maintenance.transition', $linked), ['status' => 'Completed'])->assertOk();
    $this->postJson(route('maintenance.transition', $recurring), ['status' => 'Completed'])
        ->assertOk()->assertJsonPath('maintenance.next_schedule', '2026-12-21');

    $plan->refresh();
    expect($plan->anchor_date->toDateString())->toBe('2026-12-14')
        ->and((float) $plan->anchor_odometer)->toBe(6100.0)
        ->and($plan->last_completed_maintenance_id)->toBe($linked->id)
        ->and($vehicle->fresh()->status)->toBe('Available');
});

it('treats a repeated identical save as a no-op and registers the gate from the configured matrix', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));
    $url = route('settings.maintenance-catalog.update');

    $this->putJson($url, r42Provider('provider_north', 'North Workshop'))->assertOk();
    $saved = FleetSetting::query()->sole()->only(['settings', 'updated_at']);
    $this->putJson($url, r42Provider('provider_north', 'North Workshop'))->assertOk();

    expect(FleetSetting::query()->sole()->only(['settings', 'updated_at']))->toEqual($saved)
        ->and(AuditLog::query()->where('module', 'Settings')->count())->toBe(1)
        ->and(Gate::has('settings.maintenance_catalog.update'))->toBeTrue()
        ->and(collect(config('fleet_rbac.permissions'))->flatten()->filter(fn (string $permission): bool => $permission === 'settings.maintenance_catalog.update')->count())->toBe(1);
});

it('shows the catalog controls only to Fleet Manager and keeps other settings read-only', function () {
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))->get(route('settings'))->assertOk()
        ->assertSee('id="addMaintenanceServiceType"', false)
        ->assertSee('id="addMaintenanceProvider"', false)
        ->assertSee('data-update-url="'.route('settings.maintenance-catalog.update').'"', false)
        ->assertSee('id="addFuelStation"', false)
        ->assertSee('the service types and technicians or workshops in the Maintenance section')
        ->assertDontSee('id="saveFleetSettings"', false);

    $html = $this->get(route('settings'))->getContent();
    $start = strpos($html, 'id="settingsMaintenance"');
    $section = substr($html, $start, strpos($html, 'id="settingsFuel"') - $start);
    expect(preg_match_all('/<fieldset class="settings-permission-fields"\s+disabled>/', $section))->toBe(1)
        ->and(preg_match_all('/<fieldset class="settings-permission-fields"\s*>/', $section))->toBe(1);

    $this->actingAs(User::factory()->create(['role' => 'it_admin']))->get(route('settings'))->assertOk()
        ->assertDontSee('id="addMaintenanceServiceType"', false)
        ->assertDontSee('id="addMaintenanceProvider"', false)
        ->assertDontSee(route('settings.maintenance-catalog.update'), false);
    $this->actingAs(User::factory()->create(['role' => 'maintenance']))->get(route('settings'))->assertForbidden();
});

it('tells Maintenance how to configure a missing technician or workshop', function () {
    $this->actingAs(User::factory()->create(['role' => 'maintenance']))->get(route('maintenance'))->assertOk()
        ->assertSee('id="maintenanceCatalogNotice"', false)
        ->assertSee('Ask the Fleet Manager to add one in Settings');
});
