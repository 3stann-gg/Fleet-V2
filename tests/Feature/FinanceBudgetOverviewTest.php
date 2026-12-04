<?php

use App\Exceptions\FinanceIntegrationException;
use App\Models\CostBudget;
use App\Models\User;
use App\Services\FinanceBudgetService;
use App\Services\FinanceHostResolver;
use App\Support\FinanceBudget;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    $this->mock(FinanceHostResolver::class)->shouldNotReceive('addresses');
});

function configureFinanceBudgetPilot(): void
{
    config([
        'services.finance.enabled' => true,
        'services.finance.budget_read_enabled' => true,
        'services.finance.outbound.base_url' => 'https://finance.test',
        'services.finance.outbound.key' => 'overview-fixture-finance-key',
        'services.finance.cost_center_code' => 'FLEET-01',
    ]);
}

function normalizedFinanceBudgetFixture(array $overrides = []): array
{
    return array_replace([
        'identifier' => 'synthetic-budget-001',
        'costCenter' => 'FLEET-01',
        'fiscalYear' => 2026,
        'currency' => 'PHP',
        'approvalStatus' => 'Approved',
        'allocated' => '9007199254740993.0001',
        'spent' => '25.6543',
        'remaining' => '700.0001',
        'available' => '-10.0000',
        'asOf' => new DateTimeImmutable('2026-11-20T08:30:00+00:00'),
    ], $overrides);
}

it('preserves independent four-decimal amounts and unknown amounts without touching the database', function () {
    DB::enableQueryLog();
    $budget = FinanceBudget::fromNormalized(normalizedFinanceBudgetFixture());

    expect($budget->allocated)->toBe('9007199254740993.0001')
        ->and($budget->spent)->toBe('25.6543')
        ->and($budget->remaining)->toBe('700.0001')
        ->and($budget->available)->toBe('-10.0000')
        ->and($budget->committed)->toBeNull()
        ->and(DB::getQueryLog())->toBeEmpty();
    DB::disableQueryLog();
    Http::assertNothingSent();
});

it('rejects missing or invalid normalized fields', function (string $field, mixed $value) {
    expect(fn () => FinanceBudget::fromNormalized(normalizedFinanceBudgetFixture([$field => $value])))
        ->toThrow(fn (FinanceIntegrationException $failure) => expect($failure->errorCode)->toBe('invalid_budget'));
    Http::assertNothingSent();
})->with([
    'no ID' => ['identifier', null],
    'no cost center' => ['costCenter', null],
    'invalid year' => ['fiscalYear', '2026'],
    'invalid currency' => ['currency', 'php'],
    'invalid approval value' => ['approvalStatus', []],
    'floating amount' => ['allocated', 1.25],
    'excess precision' => ['spent', '10.00001'],
    'scientific notation' => ['committed', '1e2'],
    'blank amount' => ['remaining', ''],
    'invalid available amount' => ['available', 'abc'],
    'invalid timestamp' => ['asOf', 'yesterday'],
]);

it('hides Finance by default and when budget reads are off', function () {
    $viewer = User::factory()->create(['role' => 'fleet_manager']);
    $this->actingAs($viewer)->get(route('cost-analysis'))
        ->assertOk()
        ->assertDontSee('Finance Budget Overview');
    config(['services.finance.enabled' => true]);
    $this->get(route('cost-analysis'))->assertOk()->assertDontSee('Finance Budget Overview');
    Http::assertNothingSent();
});

it('shows fiscal-year selection without attempting a provider request on page load', function () {
    configureFinanceBudgetPilot();
    config(['services.finance.expense_write_enabled' => true]);

    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->get(route('cost-analysis'))->assertOk()->assertSee('Load Finance budgets');
    Http::assertNothingSent();
});

it('shows unconfigured and rejects an invalid fiscal year without altering local budgets', function () {
    $viewer = User::factory()->create(['role' => 'fleet_manager']);
    $localBudget = CostBudget::create([
        'overall_budget' => '117.50',
        'period_type' => 'monthly',
    ]);

    config(['services.finance.enabled' => true, 'services.finance.budget_read_enabled' => true]);
    $this->actingAs($viewer)->get(route('cost-analysis', ['finance_fiscal_year' => '2026']))
        ->assertOk()
        ->assertSee('Finance Budget Overview')
        ->assertSee('Finance budget integration is not configured.');

    configureFinanceBudgetPilot();
    $this->get(route('cost-analysis', ['finance_fiscal_year' => '2026.0', 'state' => 'available', 'costCenter' => 'PILOT-002']))
        ->assertOk()
        ->assertSee('Select a four-digit fiscal year.')
        ->assertSee('Category Budget Performance')
        ->assertDontSee('synthetic-budget-001')
        ->assertDontSee('9007199254740993.0001')
        ->assertDontSee('overview-fixture-finance-key')
        ->assertDontSee('https://finance.test')
        ->assertDontSee('Remaining balance');

    $this->getJson(route('cost-analysis.budget.show'))
        ->assertOk()
        ->assertJsonPath('budget.overallBudget', 117.5)
        ->assertDontSee('synthetic-budget-001')
        ->assertDontSee('overview-fixture-finance-key');

    $this->assertDatabaseCount('cost_budgets', 1);
    $this->assertDatabaseCount('cost_budget_histories', 0);
    expect($localBudget->fresh()->overall_budget)->toBe('117.50');
    Http::assertNothingSent();
});

it('denies users without budget view permission and keeps guests out of the page', function () {
    configureFinanceBudgetPilot();
    $route = route('cost-analysis', ['finance_fiscal_year' => '2026']);
    $this->get($route)->assertRedirect(route('login'));

    $driver = User::factory()->create(['role' => 'driver']);
    $this->actingAs($driver)->get($route)
        ->assertForbidden()
        ->assertDontSee('Finance Budget Overview');

    expect(app(FinanceBudgetService::class)->overview($driver, '2026')['state'])->toBe('unauthorized');
    Http::assertNothingSent();
});

it('renders the future data states with escaped read-only amounts and timestamps in the isolated component', function (string $state) {
    $budgets = [FinanceBudget::fromNormalized(normalizedFinanceBudgetFixture(['identifier' => '<b>synthetic-budget-001</b>']))];

    $this->blade('<x-finance-budget-overview :state="$state" :budgets="$budgets" />', compact('state', 'budgets'))
        ->assertSee('<b>synthetic-budget-001</b>')
        ->assertDontSee('<b>synthetic-budget-001</b>', false)
        ->assertSee('PHP 9,007,199,254,740,993.0001')
        ->assertSee('700.0001')
        ->assertSee('PHP -10.00')
        ->assertSee('Not provided')
        ->assertSee('2026-11-20T08:30:00.000000+00:00')
        ->assertDontSee('<button', false);
})->with(['available', 'stale']);

it('renders prepared status messages without exposing supplied records', function (string $state, string $message) {
    $budgets = [FinanceBudget::fromNormalized(normalizedFinanceBudgetFixture())];

    expect(Blade::render('<x-finance-budget-overview :state="$state" :budgets="$budgets" />', compact('state', 'budgets')))
        ->toContain($message)
        ->not->toContain('synthetic-budget-001');
})->with([
    'loading' => ['loading', 'Loading Finance budgets'],
    'empty' => ['empty', 'No approved Finance budgets were found'],
    'connection failure' => ['connection_failed', 'The Finance connection failed.'],
    'unauthorized' => ['unauthorized', 'You do not have permission to view Finance budgets.'],
]);

it('rejects malformed fiscal-year query input before DNS or HTTP', function (mixed $year) {
    configureFinanceBudgetPilot();
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->get(route('cost-analysis', ['finance_fiscal_year' => $year]))
        ->assertOk()->assertSee('Select a four-digit fiscal year.');
    Http::assertNothingSent();
})->with([[''], ['0999'], ['10000'], ['20e3'], [['2026']]]);
