<?php

use App\Models\CostBudget;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\FinanceHostResolver;
use App\Services\FinanceHttpClient;
use Carbon\Carbon;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const P5_FINANCE_URL = 'https://provider.finance.test/api/v1/integrations/fleet/budgets?cost_center_code=FLEET-01&fiscal_year=2027';

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
    Http::preventStrayRequests();
});

function p5pVehicle(string $fuelType = 'Diesel', array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('P5P-####'),
        'vehicle_type' => 'Service Vehicle',
        'department' => 'Logistics',
        'brand' => 'Price',
        'model' => 'Monitor',
        'capacity' => 4,
        'powertrain_type' => $fuelType === 'Diesel' ? 'diesel' : 'gasoline',
        'fuel_type' => $fuelType,
        'tank_capacity' => 100,
        'current_fuel' => 10,
        'current_odometer' => 1000,
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $attributes));
}

function p5pFuel(Vehicle $vehicle, string $date, float $liters, float $price, ?string $fuelType = null): FuelLog
{
    static $sequence = 0;
    $sequence++;

    return FuelLog::query()->create([
        'fuel_number' => sprintf('P5P-FUEL-%05d', $sequence),
        'vehicle_id' => $vehicle->id,
        'driver_id' => Driver::query()->create([
            'first_name' => 'Price',
            'last_name' => 'Driver '.$sequence,
            'license_number' => sprintf('P5P-LIC-%05d', $sequence),
            'license_class' => 'Professional',
            'license_expiry' => '2027-12-31',
            'contact_number' => '09170000000',
            'status' => 'Available',
        ])->id,
        'fuel_amount' => $liters,
        'cost_per_liter' => $price,
        'cost' => FuelLog::calculateCost(number_format($liters, 2, '.', ''), number_format($price, 2, '.', '')),
        'odometer' => null,
        'date' => $date,
        'refuel_time' => '10:00:00',
        'fuel_type' => $fuelType ?? $vehicle->fuel_type,
    ]);
}

function p5pViewer(string $role = 'fleet_manager'): User
{
    return User::factory()->create(['role' => $role]);
}

/** @return array<string, mixed> */
function p5pProjection(array $overrides = []): array
{
    return array_merge([
        'fuel_type' => 'Diesel',
        'baseline_source' => 'manual',
        'baseline_price' => '60.00',
        'consumption_source' => 'manual',
        'monthly_liters' => '100',
        'increase_type' => 'per_liter',
        'increase_value' => '5',
        'months' => 3,
    ], $overrides);
}

/** Diesel history: Sep 100 L, Oct 120 L, Nov 80 L at rising prices, plus a December fill. */
function p5pHistory(): Vehicle
{
    $vehicle = p5pVehicle();
    p5pFuel($vehicle, '2026-09-10', 100, 58.00);
    p5pFuel($vehicle, '2026-10-10', 120, 60.00);
    p5pFuel($vehicle, '2026-11-02', 10, 60.00);
    p5pFuel($vehicle, '2026-11-15', 30, 62.00);
    p5pFuel($vehicle, '2026-11-28', 40, 63.50);
    p5pFuel($vehicle, '2026-12-05', 5, 64.00);

    return $vehicle;
}

function p5pConfigureFinance(?string $category = 'Fuel'): void
{
    config([
        'services.finance.enabled' => true,
        'services.finance.budget_read_enabled' => true,
        'services.finance.outbound.base_url' => 'https://provider.finance.test',
        'services.finance.outbound.key' => 'fixture-only-phase5-credential',
        'services.finance.cost_center_code' => 'FLEET-01',
        'fleet_fuel_analytics.finance_fuel_budget_category' => $category,
    ]);
    app()->when(FinanceHttpClient::class)->needs(Factory::class)->give(fn (): Factory => Http::getFacadeRoot());
}

/** @return array<string, mixed> */
function p5pAllocation(array $overrides = []): array
{
    return array_replace([
        'budget_id' => 'FUEL-2027',
        'cost_center_code' => 'FLEET-01',
        'department' => 'Fleet Operations',
        'fiscal_year' => 2027,
        'budget_category' => 'Fuel',
        'allocated_budget' => '50000.0000',
        'spent_amount' => '20000.0000',
        'committed_amount' => '10500.0000',
        'remaining_balance' => '30000.0000',
        'available_budget' => '19500.0000',
        'currency' => 'PHP',
        'approval_status' => 'Approved',
        'last_updated_at' => '2026-12-10T08:00:00Z',
    ], $overrides);
}

/*
|--------------------------------------------------------------------------
| Historical price monitoring
|--------------------------------------------------------------------------
*/
it('reports per-fuel-type price statistics without combining diesel and gasoline', function () {
    $diesel = p5pVehicle();
    p5pFuel($diesel, '2026-11-02', 10, 60.00);
    p5pFuel($diesel, '2026-11-15', 30, 62.00);
    p5pFuel($diesel, '2026-11-28', 20, 63.50);
    p5pFuel($diesel, '2026-10-01', 50, 50.00);
    p5pFuel(p5pVehicle('Gasoline'), '2026-11-10', 10, 58.00);

    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-prices', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']))
        ->assertOk()
        ->assertJsonPath('source', 'Fleet-recorded fuel transaction prices. These are not live or national market prices.');
    $types = collect($response->json('fuel_types'))->keyBy('fuel_type');

    expect($types['Diesel'])->toMatchArray([
        'record_count' => 3,
        'latest_price' => 63.5,
        'earliest_price' => 60,
        'simple_average_price' => 61.83,
        'volume_weighted_average_price' => 62.17,
        'minimum_price' => 60,
        'maximum_price' => 63.5,
        'price_change' => 3.5,
        'price_change_percent' => 5.83,
        'direction' => 'Increase',
        'total_liters' => 60,
        'total_expenditure' => 3730,
    ])->and($types['Gasoline']['record_count'])->toBe(1)
        ->and($types['Gasoline']['status'])->toBe('Single transaction')
        ->and($types['Gasoline']['total_liters'])->toEqual(10)
        ->and($types['Premium Gasoline']['latest_price'])->toBeNull()
        ->and($types['Premium Gasoline']['total_expenditure'])->toEqual(0);
});

it('uses transaction dates and honours vehicle and fuel type filters', function () {
    $first = p5pVehicle();
    $second = p5pVehicle();
    $record = p5pFuel($first, '2026-11-05', 10, 61.00);
    $record->forceFill(['created_at' => '2026-12-10 10:00:00'])->save();
    p5pFuel($second, '2026-11-06', 10, 70.00);

    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-prices', [
        'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'vehicle_id' => $first->id, 'fuel_type' => 'Diesel',
    ]))->assertOk();

    expect($response->json('fuel_types'))->toHaveCount(1)
        ->and($response->json('fuel_types.0.record_count'))->toBe(1)
        ->and($response->json('fuel_types.0.latest_price'))->toEqual(61)
        ->and($response->json('fuel_types.0.monthly.0.month'))->toBe('2026-11');
});

/*
|--------------------------------------------------------------------------
| Scenario projection
|--------------------------------------------------------------------------
*/
it('projects a per-litre price increase with decimal arithmetic and labels assumptions', function () {
    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection()))->assertOk();

    expect($response->json('status'))->toBe('available')
        ->and($response->json('method'))->toBe('scenario')
        ->and($response->json('projected_unit_price'))->toBe('65.00')
        ->and($response->json('baseline.label'))->toBe('User-defined baseline price (assumption)')
        ->and($response->json('consumption.label'))->toBe('User-defined monthly consumption (assumption)')
        ->and($response->json('selected'))->toMatchArray([
            'months' => 3,
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-31',
            'expected_liters' => '300.00',
            'baseline_projected_expense' => '18000.00',
            'scenario_projected_expense' => '19500.00',
            'additional_projected_expense' => '1500.00',
            'percent_cost_change' => '8.33',
        ])
        ->and(collect($response->json('periods'))->pluck('months')->all())->toBe([1, 3, 6, 12])
        ->and($response->json('budget_impact.state'))->toBe('not_requested');
});

it('projects a percentage increase and rounds half up', function () {
    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection([
        'baseline_price' => '61.45', 'increase_type' => 'percent', 'increase_value' => '10', 'months' => 1, 'monthly_liters' => '33.33',
    ])))->assertOk();

    expect($response->json('projected_unit_price'))->toBe('67.60')
        ->and($response->json('selected.baseline_projected_expense'))->toBe('2048.13')
        ->and($response->json('selected.scenario_projected_expense'))->toBe('2253.11')
        ->and($response->json('selected.additional_projected_expense'))->toBe('204.98');
});

it('uses complete months of recorded history and the latest recorded price', function () {
    p5pHistory();

    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection([
        'baseline_source' => 'latest_recorded', 'baseline_price' => null, 'consumption_source' => 'historical', 'monthly_liters' => null,
        'lookback_months' => 3, 'increase_value' => '2',
    ])))->assertOk();

    expect($response->json('status'))->toBe('available')
        ->and($response->json('baseline.price'))->toBe('64.00')
        ->and($response->json('baseline.details.date'))->toBe('2026-12-05')
        ->and($response->json('consumption.monthly_liters'))->toBe('100.00')
        ->and($response->json('consumption.coverage'))->toMatchArray(['start_date' => '2026-09-01', 'end_date' => '2026-11-30', 'months_with_transactions' => 3, 'record_count' => 5])
        ->and($response->json('historical_actual.label'))->toBe('Actual recorded expense (not projected)')
        ->and($response->json('selected.baseline_projected_expense'))->toBe('19200.00')
        ->and($response->json('selected.scenario_projected_expense'))->toBe('19800.00')
        ->and($response->json('selected.percent_cost_change'))->toBe('3.13');
});

it('uses the volume-weighted average of the history window as an optional baseline', function () {
    p5pHistory();

    $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection([
        'baseline_source' => 'volume_weighted', 'baseline_price' => null, 'lookback_months' => 3,
    ])))->assertOk()
        ->assertJsonPath('baseline.price', '60.00')
        ->assertJsonPath('baseline.details.record_count', 5)
        ->assertJsonPath('baseline.source', 'volume_weighted');
});

it('refuses incomplete or too-small history instead of fabricating consumption', function (array $dates, string $reason) {
    $vehicle = p5pVehicle();
    foreach ($dates as $date) {
        p5pFuel($vehicle, $date, 50, 60);
    }

    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection([
        'consumption_source' => 'historical', 'monthly_liters' => null, 'lookback_months' => 3,
    ])))->assertOk();

    expect($response->json('status'))->toBe('unavailable')
        ->and($response->json('reason'))->toContain($reason)
        ->and($response->json('selected'))->toBeNull()
        ->and($response->json('periods'))->toBe([]);
})->with([
    'only the current incomplete month' => [['2026-12-01', '2026-12-05', '2026-12-08'], 'No recorded transactions in the last 3 complete month(s)'],
    'a missing month' => [['2026-09-10', '2026-11-10', '2026-11-20'], 'Only 2 of 3 complete month(s) have transactions'],
    'too few transactions' => [['2026-11-10'], 'Only 1 of 3 complete month(s)'],
]);

it('requires a minimum number of transactions even when every month is covered', function () {
    config(['fleet_fuel_analytics.minimum_history_transactions' => 5]);
    p5pFuel(p5pVehicle(), '2026-11-10', 50, 60);

    $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection([
        'consumption_source' => 'historical', 'monthly_liters' => null, 'lookback_months' => 1,
    ])))->assertOk()
        ->assertJsonPath('status', 'unavailable')
        ->assertJsonPath('reason', 'Only 1 transaction(s) recorded; at least 5 are needed for a historical average.');
});

it('does not assume a baseline price when none was recorded', function () {
    $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection([
        'baseline_source' => 'latest_recorded', 'baseline_price' => null,
    ])))->assertOk()
        ->assertJsonPath('status', 'unavailable')
        ->assertJsonPath('baseline.price', null)
        ->assertJsonPath('reason', 'No recorded Diesel price exists; a baseline price is not assumed.');
});

it('refuses a scenario that makes the projected price zero or negative', function () {
    $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection(['increase_value' => '-60'])))
        ->assertOk()
        ->assertJsonPath('status', 'unavailable')
        ->assertJsonPath('reason', 'The assumed price change would make the projected unit price zero or negative.');
});

it('validates projection inputs on the server', function (array $changes, string $field) {
    $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection($changes)))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'unsupported period' => [['months' => 2], 'months'],
    'electric is not a liquid fuel' => [['fuel_type' => 'Electric'], 'fuel_type'],
    'manual baseline missing' => [['baseline_price' => null], 'baseline_price'],
    'baseline price with recorded source' => [['baseline_source' => 'latest_recorded'], 'baseline_price'],
    'manual consumption missing' => [['monthly_liters' => null], 'monthly_liters'],
    'no increase given' => [['increase_value' => null], 'increase_value'],
    'percent below minus one hundred' => [['increase_type' => 'percent', 'increase_value' => '-100'], 'increase_value'],
    'unsupported lookback' => [['lookback_months' => 2], 'lookback_months'],
]);

/*
|--------------------------------------------------------------------------
| Finance budget comparison (read-only)
|--------------------------------------------------------------------------
*/
it('never contacts Finance unless a comparison is requested and a category is configured', function (array $query, ?string $category, string $state) {
    Http::fake();
    p5pConfigureFinance($category);
    $this->mock(FinanceHostResolver::class)->shouldNotReceive('addresses');

    $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection($query)))
        ->assertOk()->assertJsonPath('budget_impact.state', $state);

    Http::assertNothingSent();
})->with([
    'not requested' => [[], 'Fuel', 'not_requested'],
    'no approved fuel category' => [['include_budget' => 1], null, 'not_configured'],
]);

it('reports Finance as unavailable rather than a zero budget when disabled', function () {
    Http::fake();
    p5pConfigureFinance();
    config(['services.finance.budget_read_enabled' => false]);

    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection(['include_budget' => 1])))->assertOk();

    expect($response->json('budget_impact.state'))->toBe('disabled')
        ->and($response->json('budget_impact'))->not->toHaveKey('available_after_scenario')
        ->and($response->json('selected.scenario_projected_expense'))->toBe('19500.00');
    Http::assertNothingSent();
});

it('compares a compatible projection with Finance available budget as a conditional read', function () {
    p5pConfigureFinance();
    $this->mock(FinanceHostResolver::class)->shouldReceive('addresses')->once()->with('provider.finance.test')->andReturn(['1.2.3.4']);
    Http::fake([P5_FINANCE_URL => Http::response(['data' => [p5pAllocation(), p5pAllocation(['budget_id' => 'MAINT-2027', 'budget_category' => 'Vehicle Maintenance'])]])]);
    $counts = fn (): array => [FuelLog::query()->count(), CostBudget::query()->count(), DB::table('audit_logs')->count()];
    $before = $counts();

    $response = $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection(['include_budget' => 1])))->assertOk();

    expect($response->json('budget_impact'))->toMatchArray([
        'state' => 'conditional',
        'baseline_projected_expense' => '18000.00',
        'scenario_projected_expense' => '19500.00',
        'available_after_baseline' => '1500.00',
        'available_after_scenario' => '0.00',
        'scenario_shortfall' => '0.00',
    ])->and($response->json('budget_impact.budget.identifier'))->toBe('FUEL-2027')
        ->and($response->json('budget_impact.budget.committed'))->toBe('10500.0000')
        ->and($response->json('budget_impact.reason'))->toContain('not already included in Finance committed amounts')
        ->and($counts())->toBe($before);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === P5_FINANCE_URL);
});

it('marks the comparison unavailable for stale, missing, ambiguous or cross-year budgets', function (array $allocations, array $query, string $state, ?string $travel) {
    if ($travel !== null) {
        $this->travelTo(Carbon::parse($travel, 'Asia/Manila'));
    }
    p5pConfigureFinance();
    $this->mock(FinanceHostResolver::class)->shouldReceive('addresses')->andReturn(['1.2.3.4']);
    Http::fake([P5_FINANCE_URL => Http::response(['data' => $allocations])]);

    $this->actingAs(p5pViewer())->getJson(route('cost-analysis.fuel-projection', p5pProjection(['include_budget' => 1, ...$query])))
        ->assertOk()
        ->assertJsonPath('budget_impact.state', $state)
        ->assertJsonMissingPath('budget_impact.available_after_scenario');
})->with([
    'stale' => [[p5pAllocation(['last_updated_at' => '2026-11-20T08:00:00Z'])], [], 'stale', null],
    'no fuel category' => [[p5pAllocation(['budget_category' => 'Vehicle Maintenance'])], [], 'no_matching_budget', null],
    'ambiguous' => [[p5pAllocation(), p5pAllocation(['budget_id' => 'FUEL-2027-B'])], [], 'ambiguous_budget', null],
    'spans two fiscal years' => [[], [], 'incompatible_period', '2026-11-10 09:00:00'],
]);

/*
|--------------------------------------------------------------------------
| Access control and read-only behaviour
|--------------------------------------------------------------------------
*/
it('restricts price monitoring and projections to Cost Analysis viewers', function (string $role, int $status) {
    $user = p5pViewer($role);

    $this->actingAs($user)->getJson(route('cost-analysis.fuel-prices', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']))->assertStatus($status);
    $this->actingAs($user)->getJson(route('cost-analysis.fuel-projection', p5pProjection()))->assertStatus($status);
})->with([
    'fleet manager' => ['fleet_manager', 200],
    'maintenance' => ['maintenance', 200],
    'IT admin' => ['it_admin', 200],
    'driver' => ['driver', 403],
    'dispatcher' => ['dispatcher', 403],
    'department head' => ['department_head', 403],
]);

it('rejects guests and offers no write method for analytics endpoints', function () {
    $this->getJson(route('cost-analysis.fuel-projection', p5pProjection()))->assertUnauthorized();

    $this->actingAs(p5pViewer())->postJson(route('cost-analysis.fuel-projection'), p5pProjection())->assertMethodNotAllowed();
    $this->actingAs(p5pViewer())->deleteJson(route('cost-analysis.fuel-prices'))->assertMethodNotAllowed();
});

it('renders the price monitoring and projection panel with honest labels', function () {
    $this->actingAs(p5pViewer())->get(route('cost-analysis'))
        ->assertOk()
        ->assertSee('Fuel Price Monitoring')
        ->assertSee('not live or national market prices')
        ->assertSee('It is not a forecast or an AI prediction')
        ->assertSee('Compare with Finance budget (read-only)')
        ->assertSee('assets/js/cost-analysis/fuel-projection.js');
});
