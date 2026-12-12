<?php

use App\Console\Commands\SendMaintenanceReminders;
use App\Models\AuditLog;
use App\Models\FleetNotification;
use App\Models\FleetSetting;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use App\Services\DispatchSuitabilityService;
use App\Services\MaintenancePlanDueCalculator;
use App\Services\VehicleMaintenancePlanningService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

function p3mVehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('P3M-####'),
        'vehicle_type' => 'Service Vehicle',
        'vehicle_condition' => 'brand_new',
        'acquisition_date' => '2026-09-01',
        'department' => 'Operations',
        'brand' => 'Planning',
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

function p3mUser(string $role = 'maintenance'): User
{
    return User::factory()->create(['role' => $role]);
}

/** @param array<string, mixed> $attributes */
function p3mPlanPayload(array $attributes = []): array
{
    return array_merge([
        'plan_type' => 'periodic',
        'time_interval_value' => 6,
        'time_interval_unit' => 'months',
        'mileage_interval_km' => 5000,
        'basis_source' => 'manufacturer_manual',
        'basis_reference' => 'Owner manual, maintenance schedule table',
        'anchor_date' => '2026-09-01',
        'anchor_odometer' => 1000,
    ], $attributes);
}

function p3mPlan(Vehicle $vehicle, array $attributes = []): VehicleMaintenancePlan
{
    return VehicleMaintenancePlan::query()->create(array_merge([
        'vehicle_id' => $vehicle->id,
        'plan_type' => 'periodic',
        'status' => 'active',
        'vehicle_condition' => $vehicle->vehicle_condition,
        'time_interval_value' => 6,
        'time_interval_unit' => 'months',
        'mileage_interval_km' => 5000,
        'basis_source' => 'authorized_personnel',
        'basis_reference' => 'Assessment P3M-1',
        'anchor_date' => '2026-09-01',
        'anchor_odometer' => 1000,
    ], $attributes));
}

function p3mWorkOrder(Vehicle $vehicle, ?VehicleMaintenancePlan $plan, array $attributes = []): Maintenance
{
    return Maintenance::query()->create(array_merge([
        'maintenance_number' => fake()->unique()->bothify('P3M-MNT-####'),
        'vehicle_id' => $vehicle->id,
        'vehicle_maintenance_plan_id' => $plan?->id,
        'request_type' => 'Normal',
        'maintenance_type' => 'Preventive Maintenance',
        'description' => 'Plan service',
        'maintenance_date' => '2026-10-22',
        'technician' => "P3M Technician \u{2014} Technician \u{2014} In-house",
        'priority' => 'Normal',
        'odometer' => 6100,
        'cost' => 100,
        'status' => 'In Progress',
    ], $attributes));
}

function p3mEvaluate(VehicleMaintenancePlan $plan, Vehicle $vehicle, string $today = '2026-10-22'): array
{
    return app(MaintenancePlanDueCalculator::class)->evaluate($plan, $vehicle, CarbonImmutable::parse($today, 'Asia/Manila'));
}

/** @return array<string, mixed> */
function p3mPlanState(VehicleMaintenancePlan $plan): array
{
    return collect($plan->fresh()->getAttributes())->except(['updated_at'])->all();
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-22 08:00:00', 'Asia/Manila'));

    FleetSetting::query()->create(['settings' => ['maintenance' => [
        'requireCost' => true,
        'overdueWarnDays' => 3,
        'serviceTypes' => [
            ['id' => 'preventive', 'name' => 'Preventive Maintenance', 'active' => true],
            ['id' => 'inspection', 'name' => 'Inspection', 'active' => true],
        ],
        'providers' => [[
            'id' => 'p3m_technician',
            'name' => 'P3M Technician',
            'type' => 'Technician',
            'contractType' => 'In-house',
            'active' => true,
        ]],
    ]]]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/*
|--------------------------------------------------------------------------
| Schema and existing-record compatibility
|--------------------------------------------------------------------------
*/
it('adds only nullable planning columns and creates no plans for existing vehicles', function () {
    $vehicle = p3mVehicle(['vehicle_condition' => null, 'acquisition_date' => null]);

    expect(Schema::hasColumns('vehicles', ['acquisition_odometer', 'maintenance_history_status', 'last_verified_service_date', 'last_verified_service_odometer', 'known_maintenance_issues']))->toBeTrue()
        ->and(Schema::hasColumn('maintenances', 'vehicle_maintenance_plan_id'))->toBeTrue()
        ->and(VehicleMaintenancePlan::query()->count())->toBe(0)
        ->and($vehicle->fresh()->acquisition_odometer)->toBeNull()
        ->and($vehicle->fresh()->maintenance_history_status)->toBeNull();

    $summary = app(VehicleMaintenancePlanningService::class)->summarize($vehicle->fresh());

    expect($summary['state'])->toBe('not_configured')
        ->and($summary['label'])->toBe('Not Configured')
        ->and($summary['plans'])->toBe([])
        ->and(collect($summary['advisories'])->pluck('code')->all())->toContain('condition_not_recorded', 'acquisition_odometer_not_recorded', 'no_active_plan');
});

it('keeps legacy work orders without a plan link unchanged on completion', function () {
    $vehicle = p3mVehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance']);
    $maintenance = p3mWorkOrder($vehicle, null);

    $this->actingAs(p3mUser())
        ->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])
        ->assertOk();

    expect($maintenance->fresh()->status)->toBe('Completed')
        ->and($maintenance->fresh()->vehicle_maintenance_plan_id)->toBeNull()
        ->and(VehicleMaintenancePlan::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'like', 'Maintenance Plan%')->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Brand-new and second-hand workflows
|--------------------------------------------------------------------------
*/
it('configures a brand-new first-service plan anchored on the recorded acquisition', function () {
    $vehicle = p3mVehicle(['acquisition_odometer' => 15]);

    $this->actingAs(p3mUser())
        ->postJson(route('maintenance.planning.store', $vehicle), p3mPlanPayload([
            'plan_type' => 'first_service',
            'time_interval_value' => 3,
            'mileage_interval_km' => 2500,
            'anchor_date' => '2026-10-01',
            'anchor_odometer' => 999,
        ]))
        ->assertCreated()
        ->assertJsonPath('planning.plans.0.plan_type', 'first_service')
        ->assertJsonPath('planning.plans.0.time.next_date', '2026-12-01')
        ->assertJsonPath('planning.plans.0.mileage.next_odometer', 2515)
        ->assertJsonPath('planning.plans.0.basis.source', 'manufacturer_manual');

    $plan = VehicleMaintenancePlan::query()->sole();

    expect($plan->anchor_date->toDateString())->toBe('2026-09-01')
        ->and((float) $plan->anchor_odometer)->toBe(15.0)
        ->and($plan->vehicle_condition)->toBe('brand_new')
        ->and($plan->basis_reference)->toBe('Owner manual, maintenance schedule table');
});

it('rejects a first-service plan for second-hand vehicles and a second first-service plan', function () {
    $secondHand = p3mVehicle(['vehicle_condition' => 'second_hand']);
    $brandNew = p3mVehicle(['acquisition_odometer' => 10]);
    $user = p3mUser();

    $this->actingAs($user)
        ->postJson(route('maintenance.planning.store', $secondHand), p3mPlanPayload(['plan_type' => 'first_service']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('plan_type');

    $this->actingAs($user)->postJson(route('maintenance.planning.store', $brandNew), p3mPlanPayload(['plan_type' => 'first_service']))->assertCreated();
    $this->actingAs($user)
        ->postJson(route('maintenance.planning.store', $brandNew), p3mPlanPayload(['plan_type' => 'first_service']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('plan_type');

    expect(VehicleMaintenancePlan::query()->count())->toBe(1);
});

it('shows distinct advisories for brand-new and second-hand vehicles', function () {
    $service = app(VehicleMaintenancePlanningService::class);
    $brandNew = collect($service->summarize(p3mVehicle())['advisories'])->pluck('code')->all();
    $secondHand = collect($service->summarize(p3mVehicle(['vehicle_condition' => 'second_hand']))['advisories'])->pluck('code')->all();

    expect($brandNew)->toContain('first_service_not_configured')
        ->and($brandNew)->not->toContain('intake_inspection_recommended')
        ->and($brandNew)->not->toContain('history_not_recorded')
        ->and($secondHand)->toContain('history_not_recorded', 'intake_inspection_recommended')
        ->and($secondHand)->not->toContain('first_service_not_configured');
});

it('records brand-new acquisition odometer without inferring it from the current odometer', function () {
    $vehicle = p3mVehicle(['current_odometer' => 1200]);
    $user = p3mUser();

    $this->actingAs($user)->putJson(route('maintenance.planning.intake', $vehicle), [])->assertOk();
    expect($vehicle->fresh()->acquisition_odometer)->toBeNull();

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), ['acquisition_odometer' => 1500])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('acquisition_odometer');

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), ['maintenance_history_status' => 'verified', 'last_verified_service_date' => '2026-09-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['maintenance_history_status', 'last_verified_service_date']);

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), ['acquisition_odometer' => 12])
        ->assertOk()
        ->assertJsonPath('planning.acquisition.odometer', 12);

    expect((float) $vehicle->fresh()->acquisition_odometer)->toBe(12.0)
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(1200.0);
});

it('requires a reason before overwriting recorded intake information and audits it', function () {
    $vehicle = p3mVehicle(['acquisition_odometer' => 12]);
    $user = p3mUser();

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), ['acquisition_odometer' => 20])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('change_reason');

    expect((float) $vehicle->fresh()->acquisition_odometer)->toBe(12.0);

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), ['acquisition_odometer' => 20, 'change_reason' => 'Delivery receipt corrected'])
        ->assertOk();

    $audit = AuditLog::query()->where('action', 'Vehicle Intake Recorded')->sole();

    expect((float) $audit->old_values['acquisition_odometer'])->toBe(12.0)
        ->and((float) $audit->new_values['acquisition_odometer'])->toBe(20.0)
        ->and($audit->description)->toContain('Delivery receipt corrected');
});

it('records second-hand intake honestly and recommends an inspection only as an advisory', function () {
    $vehicle = p3mVehicle(['vehicle_condition' => 'second_hand', 'current_odometer' => 84000]);
    $user = p3mUser();

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), [
            'maintenance_history_status' => 'unavailable',
            'last_verified_service_date' => '2026-08-01',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('last_verified_service_date');

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), [
            'acquisition_odometer' => 83950,
            'maintenance_history_status' => 'unavailable',
            'known_maintenance_issues' => 'Brake noise reported at purchase',
        ])
        ->assertOk()
        ->assertJsonPath('planning.intake.intake_inspection_recommended', true)
        ->assertJsonPath('planning.intake.last_verified_service_date', null)
        ->assertJsonPath('planning.state', 'not_configured');

    expect($vehicle->fresh()->status)->toBe('Available')
        ->and($vehicle->fresh()->readiness_status)->toBe('ready')
        ->and(Maintenance::query()->count())->toBe(0);

    p3mWorkOrder($vehicle, null, [
        'maintenance_type' => 'Inspection',
        'status' => 'Completed',
        'completion_date' => '2026-10-20',
    ]);

    $summary = app(VehicleMaintenancePlanningService::class)->summarize($vehicle->fresh());

    expect($summary['intake']['intake_inspection_recommended'])->toBeFalse()
        ->and($summary['intake']['inspection_after_acquisition'])->toBeTrue();
});

it('requires a last verified service for verified second-hand history', function () {
    $vehicle = p3mVehicle(['vehicle_condition' => 'second_hand', 'current_odometer' => 50000]);
    $user = p3mUser();

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), ['maintenance_history_status' => 'verified'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('last_verified_service_date');

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.intake', $vehicle), [
            'maintenance_history_status' => 'verified',
            'last_verified_service_date' => '2026-07-15',
            'last_verified_service_odometer' => 48000,
        ])
        ->assertOk()
        ->assertJsonPath('planning.intake.intake_inspection_recommended', false);
});

it('does not overwrite plans or history when the acquisition condition is edited later', function () {
    $vehicle = p3mVehicle(['acquisition_odometer' => 10]);
    $plan = p3mPlan($vehicle);
    $before = p3mPlanState($plan);

    $vehicle->update(['vehicle_condition' => 'second_hand']);

    $summary = app(VehicleMaintenancePlanningService::class)->summarize($vehicle->fresh());

    expect(p3mPlanState($plan))->toBe($before)
        ->and($summary['plans'][0]['condition_changed'])->toBeTrue()
        ->and(collect($summary['advisories'])->pluck('code')->all())->toContain('condition_changed');
});

/*
|--------------------------------------------------------------------------
| Interval validation and no invented defaults
|--------------------------------------------------------------------------
*/
it('rejects invalid or unsupported plan configuration', function (array $override, string $field) {
    $vehicle = p3mVehicle();

    $this->actingAs(p3mUser())
        ->postJson(route('maintenance.planning.store', $vehicle), p3mPlanPayload($override))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(VehicleMaintenancePlan::query()->count())->toBe(0);
})->with([
    'no interval at all' => [['time_interval_value' => null, 'time_interval_unit' => null, 'mileage_interval_km' => null], 'time_interval_value'],
    'zero months' => [['time_interval_value' => 0], 'time_interval_value'],
    'too many months' => [['time_interval_value' => 61], 'time_interval_value'],
    'too many weeks' => [['time_interval_value' => 105, 'time_interval_unit' => 'weeks'], 'time_interval_value'],
    'unit without value' => [['time_interval_value' => null], 'time_interval_value'],
    'value without unit' => [['time_interval_unit' => null], 'time_interval_unit'],
    'unsupported unit' => [['time_interval_unit' => 'days'], 'time_interval_unit'],
    'month-end with weeks' => [['time_interval_unit' => 'weeks', 'preserve_month_end' => true], 'preserve_month_end'],
    'zero kilometres' => [['mileage_interval_km' => 0], 'mileage_interval_km'],
    'negative kilometres' => [['mileage_interval_km' => -500], 'mileage_interval_km'],
    'excessive kilometres' => [['mileage_interval_km' => 200001], 'mileage_interval_km'],
    'missing basis source' => [['basis_source' => null], 'basis_source'],
    'unknown basis source' => [['basis_source' => 'internet'], 'basis_source'],
    'missing basis reference' => [['basis_reference' => ''], 'basis_reference'],
    'future anchor date' => [['anchor_date' => '2026-10-23'], 'anchor_date'],
    'anchor above current odometer' => [['anchor_odometer' => 1201], 'anchor_odometer'],
    'negative anchor odometer' => [['anchor_odometer' => -1], 'anchor_odometer'],
]);

it('reports missing anchors as unconfirmed instead of fabricating due dates', function () {
    $vehicle = p3mVehicle(['acquisition_date' => null]);
    $plan = p3mPlan($vehicle, ['plan_type' => 'first_service', 'anchor_date' => null, 'anchor_odometer' => null]);
    $evaluation = p3mEvaluate($plan, $vehicle);

    expect($evaluation['state'])->toBe('unconfirmed')
        ->and($evaluation['time']['next_date'])->toBeNull()
        ->and($evaluation['mileage']['next_odometer'])->toBeNull()
        ->and($evaluation['information_gaps'])->toHaveCount(2);
});

/*
|--------------------------------------------------------------------------
| Combined due calculation
|--------------------------------------------------------------------------
*/
it('evaluates mileage thresholds', function (float $current, int $upcomingKm, string $expected) {
    config(['fleet_health.maintenance.upcoming_km' => $upcomingKm]);
    $vehicle = p3mVehicle(['current_odometer' => $current]);
    $plan = p3mPlan($vehicle, ['time_interval_value' => null, 'time_interval_unit' => null, 'anchor_odometer' => 1000, 'mileage_interval_km' => 5000]);

    expect(p3mEvaluate($plan, $vehicle)['state'])->toBe($expected);
})->with([
    'far from threshold, early warning disabled' => [5900, 0, 'not_yet_due'],
    'inside early warning window' => [5600, 500, 'upcoming'],
    'outside early warning window' => [5400, 500, 'not_yet_due'],
    'exactly at threshold' => [6000, 0, 'due'],
    'past threshold' => [6000.5, 0, 'overdue'],
    'odometer below anchor' => [900, 0, 'unconfirmed'],
]);

it('evaluates calendar thresholds with the existing due-soon window', function (string $today, string $expected) {
    $vehicle = p3mVehicle();
    $plan = p3mPlan($vehicle, ['mileage_interval_km' => null, 'anchor_date' => '2026-05-15']);

    expect(p3mEvaluate($plan, $vehicle, $today)['state'])->toBe($expected);
})->with([
    ['2026-10-01', 'not_yet_due'],
    ['2026-10-16', 'upcoming'],
    ['2026-11-15', 'due'],
    ['2026-11-16', 'overdue'],
]);

it('is due when whichever threshold comes first is reached', function () {
    $mileageVehicle = p3mVehicle(['current_odometer' => 6200]);
    $mileageFirst = p3mPlan($mileageVehicle, ['anchor_date' => '2026-09-01', 'anchor_odometer' => 1000]);
    $timeVehicle = p3mVehicle(['current_odometer' => 1100]);
    $timeFirst = p3mPlan($timeVehicle, ['anchor_date' => '2026-03-01', 'anchor_odometer' => 1000]);

    $mileageEvaluation = p3mEvaluate($mileageFirst, $mileageVehicle);
    $timeEvaluation = p3mEvaluate($timeFirst, $timeVehicle);

    expect($mileageEvaluation['time']['state'])->toBe('not_yet_due')
        ->and($mileageEvaluation['mileage']['state'])->toBe('overdue')
        ->and($mileageEvaluation['state'])->toBe('overdue')
        ->and($timeEvaluation['time']['state'])->toBe('overdue')
        ->and($timeEvaluation['mileage']['state'])->toBe('not_yet_due')
        ->and($timeEvaluation['state'])->toBe('overdue');
});

it('never treats a missing odometer as zero or as not due', function () {
    $vehicle = p3mVehicle();
    $plan = p3mPlan($vehicle, ['anchor_date' => '2026-09-01']);
    $overduePlan = p3mPlan($vehicle, ['anchor_date' => '2026-01-01']);
    $zeroAnchorPlan = p3mPlan($vehicle, ['anchor_date' => '2026-09-01', 'anchor_odometer' => 0]);
    $vehicle->current_odometer = null;
    $evaluation = p3mEvaluate($plan, $vehicle);
    $zeroAnchorEvaluation = p3mEvaluate($zeroAnchorPlan, $vehicle);

    expect($zeroAnchorEvaluation['mileage']['state'])->toBe('unconfirmed')
        ->and($zeroAnchorEvaluation['mileage']['current_odometer'])->toBeNull()
        ->and($zeroAnchorEvaluation['state'])->toBe('unconfirmed');

    expect($evaluation['mileage']['state'])->toBe('unconfirmed')
        ->and($evaluation['mileage']['km_remaining'])->toBeNull()
        ->and($evaluation['time']['state'])->toBe('not_yet_due')
        ->and($evaluation['state'])->toBe('unconfirmed')
        ->and(p3mEvaluate($overduePlan, $vehicle)['state'])->toBe('overdue');
});

/*
|--------------------------------------------------------------------------
| Completion, odometer integrity and duplicate prevention
|--------------------------------------------------------------------------
*/
it('advances a periodic plan from the actual service date and odometer', function () {
    $vehicle = p3mVehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'current_odometer' => 6150]);
    $plan = p3mPlan($vehicle);
    $otherCompleted = p3mWorkOrder($vehicle, null, ['status' => 'Completed', 'completion_date' => '2026-09-01']);
    $otherBefore = $otherCompleted->fresh()->getAttributes();
    $maintenance = p3mWorkOrder($vehicle, $plan, ['odometer' => 6100]);

    $this->actingAs(p3mUser())
        ->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])
        ->assertOk();

    $plan->refresh();
    $evaluation = p3mEvaluate($plan, $vehicle->fresh());

    expect($plan->status)->toBe('active')
        ->and($plan->anchor_date->toDateString())->toBe('2026-10-22')
        ->and((float) $plan->anchor_odometer)->toBe(6100.0)
        ->and($plan->last_completed_maintenance_id)->toBe($maintenance->id)
        ->and($evaluation['time']['next_date'])->toBe('2027-04-22')
        ->and($evaluation['mileage']['next_odometer'])->toBe(11100.0)
        ->and($otherCompleted->fresh()->getAttributes())->toBe($otherBefore)
        ->and($vehicle->fresh()->status)->toBe('Available')
        ->and(AuditLog::query()->where('action', 'Maintenance Plan Service Completed')->count())->toBe(1);
});

it('completes a brand-new first-service plan once', function () {
    $vehicle = p3mVehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'acquisition_odometer' => 10]);
    $plan = p3mPlan($vehicle, ['plan_type' => 'first_service', 'anchor_odometer' => 10]);
    $maintenance = p3mWorkOrder($vehicle, $plan, ['odometer' => 1150]);
    $user = p3mUser();

    $this->actingAs($user)->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])->assertOk();

    expect($plan->fresh()->status)->toBe('completed')
        ->and($plan->fresh()->completed_at)->not->toBeNull()
        ->and((float) $plan->fresh()->anchor_odometer)->toBe(10.0);

    $after = p3mPlanState($plan);

    $this->actingAs($user)
        ->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])
        ->assertUnprocessable();

    app(VehicleMaintenancePlanningService::class)->recordCompletion($maintenance->fresh(), '2026-10-22', 1150);

    expect(p3mPlanState($plan))->toBe($after)
        ->and(AuditLog::query()->where('action', 'Maintenance Plan Service Completed')->count())->toBe(1);
});

it('rejects impossible service odometers without partial completion', function (?int $odometer, string $field) {
    $vehicle = p3mVehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'acquisition_odometer' => 500]);
    $plan = p3mPlan($vehicle, ['anchor_odometer' => 1000]);
    $maintenance = p3mWorkOrder($vehicle, $plan, ['odometer' => $odometer]);
    $planBefore = p3mPlanState($plan);
    $maintenanceBefore = $maintenance->fresh()->getAttributes();

    $this->actingAs(p3mUser())
        ->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(p3mPlanState($plan))->toBe($planBefore)
        ->and($maintenance->fresh()->getAttributes())->toBe($maintenanceBefore)
        ->and($vehicle->fresh()->status)->toBe('Maintenance');
})->with([
    'missing odometer on mileage plan' => [null, 'odometer'],
    'odometer rollback below previous service' => [999, 'odometer'],
]);

it('prevents duplicate open work orders and invalid plan links', function () {
    $vehicle = p3mVehicle();
    $plan = p3mPlan($vehicle);
    $otherPlan = p3mPlan(p3mVehicle());
    $user = p3mUser();
    $payload = [
        'request_type' => 'Normal',
        'vehicle_id' => $vehicle->id,
        'vehicle_maintenance_plan_id' => $plan->id,
        'maintenance_type' => 'Preventive Maintenance',
        'description' => 'Linked plan service',
        'maintenance_date' => '2026-10-29',
        'technician' => "P3M Technician \u{2014} Technician \u{2014} In-house",
        'priority' => 'Normal',
        'odometer' => 1200,
        'cost' => 100,
    ];

    $this->actingAs($user)->postJson(route('maintenance.store'), $payload)->assertCreated();
    $this->actingAs($user)->postJson(route('maintenance.store'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('vehicle_maintenance_plan_id');
    $this->actingAs($user)->postJson(route('maintenance.store'), [...$payload, 'vehicle_maintenance_plan_id' => $otherPlan->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('vehicle_maintenance_plan_id');
    $this->actingAs($user)->postJson(route('maintenance.store'), [
        ...$payload,
        'vehicle_maintenance_plan_id' => $otherPlan->id,
        'vehicle_id' => $otherPlan->vehicle_id,
        'recurrence_enabled' => true,
        'recurrence_frequency' => 'weekly',
        'recurrence_interval' => 1,
        'recurrence_preserve_month_end' => false,
    ])->assertUnprocessable()->assertJsonValidationErrors('vehicle_maintenance_plan_id');

    expect(Maintenance::query()->where('vehicle_maintenance_plan_id', $plan->id)->count())->toBe(1)
        ->and(Maintenance::query()->where('vehicle_maintenance_plan_id', $otherPlan->id)->count())->toBe(0);
});

it('never auto-completes a plan or creates work orders when its date passes', function () {
    $vehicle = p3mVehicle();
    $plan = p3mPlan($vehicle, ['anchor_date' => '2025-01-01']);
    $before = p3mPlanState($plan);

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    expect(p3mPlanState($plan))->toBe($before)
        ->and(Maintenance::query()->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Plan changes, RBAC and audit
|--------------------------------------------------------------------------
*/
it('audits interval changes and reschedules with a required reason', function () {
    $vehicle = p3mVehicle();
    $user = p3mUser();
    $this->actingAs($user)->postJson(route('maintenance.planning.store', $vehicle), p3mPlanPayload())->assertCreated();
    $plan = VehicleMaintenancePlan::query()->sole();

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.update', $plan), p3mPlanPayload(['mileage_interval_km' => 7500]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('change_reason');

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.update', $plan), p3mPlanPayload(['mileage_interval_km' => 7500, 'change_reason' => 'Severe-duty schedule applies']))
        ->assertOk()
        ->assertJsonPath('planning.plans.0.mileage.interval_km', 7500);

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.update', $plan), p3mPlanPayload(['mileage_interval_km' => 7500, 'anchor_date' => '2026-10-01', 'change_reason' => 'Verified service record found']))
        ->assertOk();

    $this->actingAs($user)
        ->postJson(route('maintenance.planning.retire', $plan), ['change_reason' => 'Vehicle reassigned to a new schedule'])
        ->assertOk();

    $this->actingAs($user)
        ->putJson(route('maintenance.planning.update', $plan), p3mPlanPayload(['change_reason' => 'Attempt after retirement']))
        ->assertUnprocessable();

    expect(AuditLog::query()->pluck('action')->all())->toContain(
        'Maintenance Plan Created',
        'Maintenance Plan Interval Changed',
        'Maintenance Plan Rescheduled',
        'Maintenance Plan Retired',
    )
        ->and(AuditLog::query()->where('action', 'Maintenance Plan Interval Changed')->sole()->old_values['mileage_interval_km'])->toBe(5000)
        ->and($plan->fresh()->status)->toBe('retired');
});

it('rejects planning changes from roles without maintenance update permission', function (string $role) {
    $vehicle = p3mVehicle();
    $plan = p3mPlan($vehicle);
    $before = p3mPlanState($plan);
    $user = p3mUser($role);

    $this->actingAs($user)->postJson(route('maintenance.planning.store', $vehicle), p3mPlanPayload())->assertForbidden();
    $this->actingAs($user)->putJson(route('maintenance.planning.update', $plan), p3mPlanPayload(['change_reason' => 'Unauthorized change']))->assertForbidden();
    $this->actingAs($user)->postJson(route('maintenance.planning.retire', $plan), ['change_reason' => 'Unauthorized change'])->assertForbidden();
    $this->actingAs($user)->putJson(route('maintenance.planning.intake', $vehicle), ['acquisition_odometer' => 5])->assertForbidden();

    expect(p3mPlanState($plan))->toBe($before)
        ->and($vehicle->fresh()->acquisition_odometer)->toBeNull()
        ->and(VehicleMaintenancePlan::query()->count())->toBe(1);
})->with(['fleet_manager', 'dispatcher', 'it_admin', 'driver', 'department_head']);

it('lets view-only roles read planning but blocks roles without maintenance access', function () {
    $vehicle = p3mVehicle();

    $this->actingAs(p3mUser('fleet_manager'))->getJson(route('maintenance.planning.show', $vehicle))->assertOk()->assertJsonPath('planning.state', 'not_configured');
    $this->actingAs(p3mUser('driver'))->getJson(route('maintenance.planning.show', $vehicle))->assertForbidden();
    $this->actingAs(p3mUser('department_head'))->getJson(route('maintenance.planning.index'))->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Scheduled reminders
|--------------------------------------------------------------------------
*/
it('registers the reminder command and its daily schedule', function () {
    expect(Artisan::all())->toHaveKey('fleet:maintenance-reminders')
        ->and(app(SendMaintenanceReminders::class))->toBeInstanceOf(Isolatable::class);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'fleet:maintenance-reminders'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 6 * * *')
        ->and($event->timezone)->toBe('Asia/Manila')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

it('creates reminders without a page visit, only for authorized users, without duplicates', function () {
    Mail::fake();
    Notification::fake();

    $maintenanceUser = p3mUser('maintenance');
    $fleetManager = p3mUser('fleet_manager');
    $driver = p3mUser('driver');
    $inactive = User::factory()->create(['role' => 'maintenance', 'status' => 'inactive']);

    $mileageVehicle = p3mVehicle(['current_odometer' => 6200]);
    $mileagePlan = p3mPlan($mileageVehicle, ['time_interval_value' => null, 'time_interval_unit' => null]);
    $timeVehicle = p3mVehicle();
    $timePlan = p3mPlan($timeVehicle, ['mileage_interval_km' => null, 'anchor_date' => '2026-04-23']);
    $farVehicle = p3mVehicle();
    p3mPlan($farVehicle, ['mileage_interval_km' => null, 'anchor_date' => '2026-10-01']);
    $legacyVehicle = p3mVehicle();
    $legacy = p3mWorkOrder($legacyVehicle, null, ['status' => 'Completed', 'completion_date' => '2026-10-01', 'next_schedule' => '2026-10-20']);

    expect(auth()->check())->toBeFalse();

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();
    $firstCount = FleetNotification::query()->count();
    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    $keys = FleetNotification::query()->where('user_id', $maintenanceUser->id)->pluck('event_key')->sort()->values()->all();

    expect(FleetNotification::query()->count())->toBe($firstCount)
        ->and($keys)->toBe(collect([
            "maintenance_due:{$legacy->id}:2026-10-20",
            "maintenance_plan_due:{$mileagePlan->id}:mileage:6000",
            "maintenance_plan_due:{$timePlan->id}:time:2026-10-23",
        ])->sort()->values()->all())
        ->and(FleetNotification::query()->where('user_id', $fleetManager->id)->count())->toBe(3)
        ->and(FleetNotification::query()->where('user_id', $driver->id)->count())->toBe(0)
        ->and(FleetNotification::query()->where('user_id', $inactive->id)->count())->toBe(0)
        ->and(FleetNotification::query()->where('event_key', "maintenance_plan_due:{$mileagePlan->id}:mileage:6000")->first()->title)->toBe('Maintenance Overdue');

    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('creates a new reminder only after completion moves the plan threshold', function () {
    $user = p3mUser();
    $vehicle = p3mVehicle(['current_odometer' => 6200, 'status' => 'Maintenance', 'readiness_status' => 'maintenance']);
    $plan = p3mPlan($vehicle, ['time_interval_value' => null, 'time_interval_unit' => null]);

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();
    expect(FleetNotification::query()->where('user_id', $user->id)->count())->toBe(1);

    $maintenance = p3mWorkOrder($vehicle, $plan, ['odometer' => 6200]);
    $this->actingAs($user)->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])->assertOk();

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    expect(FleetNotification::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(p3mEvaluate($plan->fresh(), $vehicle->fresh())['state'])->toBe('not_yet_due');
});

/*
|--------------------------------------------------------------------------
| Dispatch safety
|--------------------------------------------------------------------------
*/
it('keeps plan thresholds advisory in dispatch suitability', function () {
    $vehicle = p3mVehicle(['current_odometer' => 6200]);
    $withoutPlan = p3mVehicle();
    p3mPlan($vehicle);
    $reservation = new Reservation([
        'passenger_count' => 1,
        'priority' => 'Normal',
        'request_type' => 'Administrative Trip',
        'reservation_date' => '2026-10-24',
        'reservation_time' => '09:00',
    ]);
    $service = app(DispatchSuitabilityService::class);

    $planned = $service->evaluate($reservation, $vehicle->fresh());
    $plain = $service->evaluate($reservation, $withoutPlan->fresh());

    expect($planned['maintenance_plan']['impact'])->toBe('warning')
        ->and($planned['maintenance_plan']['state'])->toBe('overdue')
        ->and($planned['blocking_concerns'])->not->toContain($planned['maintenance_plan']['message'])
        ->and($planned['warnings'])->toContain($planned['maintenance_plan']['message'])
        ->and($plain['maintenance_plan']['impact'])->toBe('neutral')
        ->and($plain['warnings'])->not->toContain($planned['maintenance_plan']['message']);
});

it('renders the planning modal with management forms only for maintenance personnel', function () {
    $this->actingAs(p3mUser('maintenance'))
        ->get(route('maintenance'))
        ->assertOk()
        ->assertSee('id="maintenancePlanningModal"', false)
        ->assertSee('id="planningPlanForm"', false)
        ->assertSee('id="planningIntakeForm"', false)
        ->assertSee('id="maintenancePlanLink"', false)
        ->assertSee('assets/js/maintenance/maintenance-planning.js', false);

    $this->actingAs(p3mUser('fleet_manager'))
        ->get(route('maintenance'))
        ->assertOk()
        ->assertSee('id="maintenancePlanningModal"', false)
        ->assertDontSee('id="planningPlanForm"', false)
        ->assertDontSee('id="planningIntakeForm"', false);
});
