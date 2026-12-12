<?php

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\FinanceExpense;
use App\Models\FleetNotification;
use App\Models\FleetSetting;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use App\Support\FinanceExpensePayload;
use Tests\MySqlConcurrency\Support\ConcurrentProcessRunner;
use Tests\MySqlConcurrency\Support\DatabaseBarrier;
use Tests\MySqlConcurrency\Support\HarnessEnvironment;

$p8SettingIds = [];

beforeEach(function () use (&$p8SettingIds) {
    $setting = FleetSetting::query()->create(['settings' => [
        'maintenance' => [
            'requireCost' => false,
            'overdueWarnDays' => 3,
            'serviceTypes' => [['id' => 'preventive', 'name' => 'Preventive Maintenance', 'active' => true]],
            'providers' => [[
                'id' => 'p8_workshop', 'name' => 'P8 Concurrency Workshop', 'type' => 'Workshop',
                'contractType' => 'In-house', 'active' => true,
            ]],
        ],
        'notifications' => ['maintenanceDue' => true],
    ]]);
    $p8SettingIds[] = $setting->id;
});

afterEach(function () use (&$p8SettingIds) {
    FleetSetting::query()->whereKey($p8SettingIds)->delete();
    $p8SettingIds = [];
});

/**
 * Starts every worker in its own process and MySQL session and returns their decoded results.
 *
 * @param  array<string, array{action: string, payload: array<string, int|string|null>}>  $workers
 * @param  list<string>  $points
 * @return array<string, array<string, int|string|null>>
 */
function p8RunWorkers(array $workers, array $points): array
{
    $barrier = 'p8-'.str()->uuid();

    foreach ($points as $point) {
        DatabaseBarrier::reset($barrier.'-'.$point);
    }

    $commands = [];

    foreach ($workers as $participant => $worker) {
        $commands[$participant] = HarnessEnvironment::workerCommand(base_path(), $worker['action'], [
            ...$worker['payload'],
            'barrier' => $barrier,
            'participant' => $participant,
            'participants' => count($workers),
        ]);
    }

    $results = collect((new ConcurrentProcessRunner)->run($commands, 30))
        ->map(fn (array $result): array => json_decode(trim($result['output']), true, 512, JSON_THROW_ON_ERROR));

    expect($results->pluck('connection_id')->unique())->toHaveCount(count($workers));

    return $results->all();
}

function p8Vehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create([
        'plate_number' => 'P8C-'.str()->upper(str()->random(8)), 'vehicle_type' => 'Service Vehicle',
        'brand' => 'P8', 'model' => 'Concurrency Harness', 'capacity' => 4, 'powertrain_type' => 'diesel',
        'fuel_type' => 'Diesel', 'tank_capacity' => 100, 'current_fuel' => 20,
        'status' => 'Available', 'readiness_status' => 'ready', ...$attributes,
    ]);
}

it('keeps the highest odometer reading when two readings race for one vehicle', function () {
    $vehicle = p8Vehicle(['current_odometer' => 1000, 'odometer_status' => 'confirmed', 'odometer_recorded_at' => now()->subDay()]);

    $results = p8RunWorkers([
        'lower' => ['action' => 'p8_odometer_record', 'payload' => ['vehicle_id' => $vehicle->id, 'reading' => '2000']],
        'higher' => ['action' => 'p8_odometer_record', 'payload' => ['vehicle_id' => $vehicle->id, 'reading' => '3000']],
    ], ['start']);

    $vehicle->refresh();

    expect((float) $vehicle->current_odometer)->toBe(3000.0)
        ->and($results['higher']['outcome'])->toBe('advanced')
        ->and($results['lower']['outcome'])->toBeIn(['advanced', 'rejected'])
        ->and($vehicle->odometer_source)->toBe('vehicle_update')
        ->and($vehicle->odometer_status)->toBe('confirmed');
});

it('lets one of two simultaneous completions advance a linked maintenance plan exactly once', function () {
    $vehicle = p8Vehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'current_odometer' => 1500]);
    $plan = VehicleMaintenancePlan::query()->create([
        'vehicle_id' => $vehicle->id, 'plan_type' => VehicleMaintenancePlan::TYPE_PERIODIC, 'status' => VehicleMaintenancePlan::STATUS_ACTIVE,
        'vehicle_condition' => 'brand_new', 'time_interval_value' => 3, 'time_interval_unit' => 'months',
        'basis_source' => 'synthetic', 'basis_reference' => 'P8 concurrency schedule', 'anchor_date' => '2026-08-01',
    ]);
    $maintenance = Maintenance::query()->create([
        'maintenance_number' => 'P8C-MNT-'.str()->upper(str()->random(8)), 'vehicle_id' => $vehicle->id,
        'vehicle_maintenance_plan_id' => $plan->id, 'request_type' => 'Normal', 'maintenance_type' => 'Preventive Maintenance',
        'description' => 'Synthetic plan-linked completion race', 'maintenance_date' => '2026-11-07',
        'technician' => 'P8 Concurrency Workshop', 'priority' => 'Normal', 'cost' => 0, 'status' => 'In Progress',
    ]);
    $users = fn (): int => User::factory()->create(['email' => 'p8-'.str()->uuid().'@example.test', 'role' => 'maintenance', 'status' => 'active'])->id;
    $barrierPoints = ['vehicle-lock-ready'];

    $results = p8RunWorkers([
        'first' => ['action' => 'complete_maintenance', 'payload' => ['maintenance_id' => $maintenance->id, 'user_id' => $users(), 'test_now' => '2026-11-07']],
        'second' => ['action' => 'complete_maintenance', 'payload' => ['maintenance_id' => $maintenance->id, 'user_id' => $users(), 'test_now' => '2026-11-07']],
    ], $barrierPoints);

    $plan->refresh();

    expect(collect($results)->pluck('outcome')->sort()->values()->all())->toBe(['completed', 'lifecycle_rejected'])
        ->and($plan->last_completed_maintenance_id)->toBe($maintenance->id)
        ->and($plan->anchor_date?->toDateString())->toBe('2026-11-07')
        ->and($plan->status)->toBe(VehicleMaintenancePlan::STATUS_ACTIVE)
        ->and(AuditLog::query()->where('auditable_type', VehicleMaintenancePlan::class)->where('auditable_id', $plan->id)->count())->toBe(1)
        ->and($maintenance->fresh()->status)->toBe('Completed');
});

it('creates one reminder per event when two reminder runs overlap for the same user', function () {
    $user = User::factory()->create(['email' => 'p8-reminder-'.str()->uuid().'@example.test', 'role' => 'maintenance', 'status' => 'active']);
    $vehicle = p8Vehicle();
    Maintenance::query()->create([
        'maintenance_number' => 'P8C-MNT-'.str()->upper(str()->random(8)), 'vehicle_id' => $vehicle->id,
        'request_type' => 'Normal', 'maintenance_type' => 'Preventive Maintenance', 'description' => 'Synthetic reminder race',
        'maintenance_date' => now()->subMonth()->toDateString(), 'completion_date' => now()->subMonth()->toDateString(),
        'next_schedule' => now()->addDay()->toDateString(), 'technician' => 'P8 Concurrency Workshop',
        'priority' => 'Normal', 'cost' => 0, 'status' => 'Completed',
    ]);

    p8RunWorkers([
        'first' => ['action' => 'p8_maintenance_reminders', 'payload' => ['user_id' => $user->id]],
        'second' => ['action' => 'p8_maintenance_reminders', 'payload' => ['user_id' => $user->id]],
    ], ['start']);

    $notifications = FleetNotification::query()->where('user_id', $user->id)->get();

    expect($notifications)->not->toBeEmpty()
        ->and($notifications->pluck('event_key')->duplicates())->toBeEmpty();
});

it('rejects a fuel edit that races a Finance submission holding the source record', function () {
    $vehicle = p8Vehicle(['current_odometer' => 1500]);
    $driver = Driver::query()->create([
        'first_name' => 'P8', 'last_name' => str()->upper(str()->random(6)), 'license_number' => 'P8C-LIC-'.str()->upper(str()->random(6)),
        'license_class' => 'Professional', 'license_expiry' => '2027-12-31', 'contact_number' => '09170000000', 'status' => 'Available',
    ]);
    $fuelLog = FuelLog::query()->create([
        'fuel_number' => 'P8C-FUEL-'.str()->upper(str()->random(6)), 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
        'fuel_amount' => 20, 'cost_per_liter' => 60, 'cost' => 1200, 'odometer' => 1500, 'date' => '2026-12-10',
        'refuel_time' => '08:00:00', 'fuel_type' => 'Diesel', 'receipt_number' => 'A-0001', 'payment_method' => 'Company Account',
        'notes' => 'Original synthetic record',
    ]);
    $preparer = User::factory()->create(['email' => 'p8-preparer-'.str()->uuid().'@example.test', 'role' => 'maintenance', 'status' => 'active']);
    $expense = FinanceExpense::query()->create([
        'source_fuel_log_id' => $fuelLog->id, 'fuel_number' => $fuelLog->fuel_number, 'instance_namespace' => 'SYNTHETIC',
        'fleet_transaction_id' => 'FLEET-SYNTHETIC-P8C-'.$fuelLog->id, 'document_claim' => 'p8c-claim-'.$fuelLog->id,
        'canonical_document_claim' => 'p8c-claim-'.$fuelLog->id, 'cost_center_code' => 'FLEET-01', 'budget_category' => 'Fuel',
    ]);
    $version = $expense->evidenceVersions()->create([
        'version' => 1, 'details' => ['receipt_date' => '2026-12-10', 'total_amount' => '1200.00'],
        'source_digest' => FinanceExpensePayload::sourceDigest($fuelLog->fresh()), 'receipt_path' => 'synthetic/receipt.pdf',
        'receipt_sha256' => hash('sha256', 'synthetic receipt'), 'receipt_mime' => 'application/pdf', 'receipt_size' => 17,
        'scan_state' => 'clean', 'prepared_by' => $preparer->id,
    ]);
    $before = $fuelLog->fresh()->getAttributes();
    $editor = User::factory()->create(['email' => 'p8-editor-'.str()->uuid().'@example.test', 'role' => 'maintenance', 'status' => 'active']);

    $results = p8RunWorkers([
        'finance' => ['action' => 'p8_finance_submission_hold', 'payload' => [
            'fuel_log_id' => $fuelLog->id, 'evidence_version_id' => $version->id, 'actor_id' => $preparer->id,
        ]],
        'editor' => ['action' => 'p8_fuel_edit', 'payload' => ['fuel_log_id' => $fuelLog->id, 'user_id' => $editor->id]],
    ], ['finance-locked']);

    expect($results['finance']['outcome'])->toBe('submission_committed')
        ->and($results['editor']['http_status'])->toBe(422)
        ->and($results['editor']['message'])->toBe('This fuel record is the source of a Finance expense that has been submitted. It cannot be edited unless Finance returns the expense for correction.')
        ->and($results['editor']['elapsed_ms'])->toBeGreaterThanOrEqual(300)
        ->and($fuelLog->fresh()->getAttributes())->toBe($before)
        ->and($expense->operations()->count())->toBe(1);
});

it('keeps both entries in one settings record when two first-ever narrow settings saves race', function (string $isolation, string $secondAction) {
    FleetSetting::query()->delete();
    $auditFloor = (int) AuditLog::query()->max('id');
    $manager = fn (): int => User::factory()->create(['email' => 'p8-settings-'.str()->uuid().'@example.test', 'role' => 'fleet_manager', 'status' => 'active'])->id;
    $suffix = str()->upper(str()->random(6));

    $results = p8RunWorkers([
        'catalog' => ['action' => 'p8_settings_catalog_save', 'payload' => [
            'user_id' => $manager(), 'isolation' => $isolation, 'entry_id' => 'provider_p8c_'.$suffix, 'entry_name' => 'P8C Race Workshop '.$suffix,
        ]],
        'other' => ['action' => $secondAction, 'payload' => [
            'user_id' => $manager(), 'isolation' => $isolation, 'entry_id' => 'other_p8c_'.$suffix, 'entry_name' => 'P8C Race Entry '.$suffix,
        ]],
    ], ['start']);

    $rows = FleetSetting::query()->orderBy('id')->get();
    $current = $rows->last()?->settings ?? [];
    $providers = collect($current['maintenance']['providers'] ?? [])->pluck('id');
    $stations = collect($current['fuel']['fuelStations'] ?? [])->pluck('id');
    $audits = AuditLog::query()->where('id', '>', $auditFloor)->where('module', 'Settings')->get();

    try {
        expect(collect($results)->pluck('isolation')->unique()->all())->toBe([str_replace(' ', '-', $isolation)])
            ->and(collect($results)->pluck('http_status')->all())->toBe([200, 200])
            ->and($rows)->toHaveCount(1)
            ->and($providers->contains('provider_p8c_'.$suffix))->toBeTrue()
            ->and($secondAction === 'p8_settings_fuel_station_save' ? $stations->contains('other_p8c_'.$suffix) : $providers->contains('other_p8c_'.$suffix))->toBeTrue()
            ->and($audits)->toHaveCount(2)
            ->and($audits->pluck('auditable_id')->unique()->all())->toBe([$rows->first()->id]);
    } finally {
        FleetSetting::query()->delete();
    }
})->with([
    'repeatable read, catalog and fuel station' => ['REPEATABLE READ', 'p8_settings_fuel_station_save'],
    'repeatable read, two catalog entries' => ['REPEATABLE READ', 'p8_settings_catalog_save'],
    'read committed, catalog and fuel station' => ['READ COMMITTED', 'p8_settings_fuel_station_save'],
    'read committed, two catalog entries' => ['READ COMMITTED', 'p8_settings_catalog_save'],
]);
