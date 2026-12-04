<?php

use App\Exceptions\FinanceIntegrationException;
use App\Models\CostBudget;
use App\Models\User;
use App\Services\FinanceBudgetProvider;
use App\Services\FinanceHostResolver;
use App\Services\FinanceHttpClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const FINANCE_PROVIDER_FIXTURE_URL = 'https://provider.finance.test/api/v1/integrations/fleet/budgets?cost_center_code=FLEET-01&fiscal_year=2027';
const FINANCE_PROVIDER_FIXTURE_KEY = 'fixture-only-provider-credential';

function financeProviderAllocation(array $overrides = []): array
{
    return array_replace([
        'budget_id' => 27,
        'cost_center_code' => 'FLEET-01',
        'department' => 'Fleet Operations',
        'fiscal_year' => 2027,
        'budget_category' => 'Vehicle Maintenance',
        'allocated_budget' => '9007199254740993.0001',
        'spent_amount' => '9007199254740995.0123',
        'committed_amount' => '14.5000',
        'remaining_balance' => '-2.3456',
        'available_budget' => '-16.8456',
        'currency' => 'PHP',
        'approval_status' => 'Approved',
        'last_updated_at' => '2026-11-20T08:30:00.123456Z',
    ], $overrides);
}

beforeEach(function () {
    config([
        'services.finance.enabled' => true,
        'services.finance.budget_read_enabled' => true,
        'services.finance.outbound.base_url' => 'https://provider.finance.test',
        'services.finance.outbound.key' => FINANCE_PROVIDER_FIXTURE_KEY,
        'services.finance.cost_center_code' => 'FLEET-01',
    ]);
    Http::preventStrayRequests();
    $this->app->when(FinanceHttpClient::class)
        ->needs(Factory::class)
        ->give(fn (): Factory => Http::getFacadeRoot());
    $this->mock(FinanceHostResolver::class)->shouldReceive('addresses')->once()
        ->with('provider.finance.test')->andReturn(['1.2.3.4']);
});

it('maps all 13 fields for multiple allocations and preserves the authoritative amounts without database access', function () {
    Http::fake([FINANCE_PROVIDER_FIXTURE_URL => Http::response(['data' => [
        financeProviderAllocation(),
        financeProviderAllocation(['budget_id' => 'FLEET-BUD-28', 'fiscal_year' => '2027', 'department' => null, 'budget_category' => null, 'last_updated_at' => '2026-11-20T08:30:00+00:00']),
    ]])]);

    DB::enableQueryLog();
    [$first, $second] = app(FinanceBudgetProvider::class)->listForYear(2027);
    expect(DB::getQueryLog())->toBeEmpty();
    DB::disableQueryLog();

    expect((array) $first)->toEqual([
        'identifier' => '27',
        'costCenter' => 'FLEET-01',
        'department' => 'Fleet Operations',
        'fiscalYear' => 2027,
        'category' => 'Vehicle Maintenance',
        'currency' => 'PHP',
        'approvalStatus' => 'Approved',
        'allocated' => '9007199254740993.0001',
        'spent' => '9007199254740995.0123',
        'committed' => '14.5000',
        'remaining' => '-2.3456',
        'available' => '-16.8456',
        'asOf' => new DateTimeImmutable('2026-11-20T08:30:00.123456Z'),
    ])->and($second->identifier)->toBe('FLEET-BUD-28')
        ->and($second->fiscalYear)->toBe(2027)
        ->and($second->asOf->format(DATE_ATOM))->toBe('2026-11-20T08:30:00+00:00')
        ->and($second->department)->toBeNull()
        ->and($second->category)->toBeNull();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === FINANCE_PROVIDER_FIXTURE_URL
        && $request->hasHeader('X-API-Key', FINANCE_PROVIDER_FIXTURE_KEY)
        && $request->hasHeader('Accept', 'application/json'));
});

it('separates the authorized year view and local budgets and ignores extra request parameters', function () {
    $viewer = User::factory()->create(['role' => 'fleet_manager']);
    $local = CostBudget::create(['overall_budget' => '117.50', 'period_type' => 'monthly']);
    Http::fake([FINANCE_PROVIDER_FIXTURE_URL => Http::response(['data' => [
        financeProviderAllocation(['department' => '<script>escaped</script>']),
        financeProviderAllocation(['budget_id' => 'FLEET-BUD-28']),
    ]])]);

    $this->actingAs($viewer)->get(route('cost-analysis', [
        'finance_fiscal_year' => '2027',
        'cost_center_code' => 'FLEET-02',
        'fiscal_year' => '2028',
        'url' => 'https://other.test',
    ]))->assertOk()
        ->assertSee('Finance Budget Overview')
        ->assertSee('Read-only allocations from Finance')
        ->assertSee('Provider last updated')
        ->assertSee('2026-11-20T08:30:00.123456+00:00')
        ->assertSee('2026-11-20 08:30:00 +00:00')
        ->assertSee('Vehicle Maintenance')
        ->assertSee('FLEET-01')
        ->assertSee('FLEET-BUD-28')
        ->assertSee('PHP 9,007,199,254,740,993.0001')
        ->assertSee('-2.3456')
        ->assertSee('-16.8456')
        ->assertSee('<script>escaped</script>')
        ->assertDontSee('<script>escaped</script>', false)
        ->assertDontSee(FINANCE_PROVIDER_FIXTURE_KEY)
        ->assertDontSee('provider.finance.test')
        ->assertSee('Category Budget Performance');

    $this->getJson(route('cost-analysis.budget.show'))->assertOk()
        ->assertJsonPath('budget.overallBudget', 117.5)
        ->assertDontSee('FLEET-BUD-28');
    $this->assertDatabaseCount('cost_budgets', 1);
    $this->assertDatabaseCount('cost_budget_histories', 0);
    expect($local->fresh()->overall_budget)->toBe('117.50');
    Http::assertSentCount(1);
});

it('fails the entire response for an invalid row or duplicate ID', function (array $overrides) {
    Http::fake([FINANCE_PROVIDER_FIXTURE_URL => Http::response(['data' => [
        financeProviderAllocation(),
        financeProviderAllocation($overrides),
    ]])]);

    expect(fn () => app(FinanceBudgetProvider::class)->listForYear(2027))
        ->toThrow(fn (FinanceIntegrationException $failure) => expect($failure->errorCode)->toBe('invalid_response'));
    Http::assertSentCount(1);
})->with([
    'different cost center' => [['budget_id' => 28, 'cost_center_code' => 'FLEET-02']],
    'different year' => [['budget_id' => 28, 'fiscal_year' => 2028]],
    'different string year' => [['budget_id' => 28, 'fiscal_year' => '2028']],
    'malformed string year' => [['budget_id' => 28, 'fiscal_year' => '2027.0']],
    'unapproved' => [['budget_id' => 28, 'approval_status' => 'Pending']],
    'currency mismatch' => [['budget_id' => 28, 'currency' => 'USD']],
    'missing identifier value' => [['budget_id' => null]],
    'unstable identifier' => [['budget_id' => 2.5]],
    'duplicate' => [['budget_id' => '27']],
    'numeric money' => [['budget_id' => 28, 'allocated_budget' => 1000]],
    'wrong scale' => [['budget_id' => 28, 'spent_amount' => '1000.00']],
    'unknown committed' => [['budget_id' => 28, 'committed_amount' => null]],
    'scientific notation' => [['budget_id' => 28, 'remaining_balance' => '1e5']],
    'localized amount' => [['budget_id' => 28, 'available_budget' => '1,234.5678']],
    'invalid timestamp' => [['budget_id' => 28, 'last_updated_at' => '2026-02-30T08:30:00Z']],
    'timestamp without timezone' => [['budget_id' => 28, 'last_updated_at' => '2026-11-20T08:30:00']],
    'invalid text field' => [['budget_id' => 28, 'budget_category' => ['invalid']]],
]);

it('rejects missing fields and unexpected envelope structures', function (Closure $response) {
    Http::fake([FINANCE_PROVIDER_FIXTURE_URL => Http::response($response())]);

    expect(fn () => app(FinanceBudgetProvider::class)->listForYear(2027))
        ->toThrow(fn (FinanceIntegrationException $failure) => expect($failure->errorCode)->toBe('invalid_response'));
})->with([
    'bare array' => [fn () => [financeProviderAllocation()]],
    'data as object' => [fn () => ['data' => (object) ['result' => financeProviderAllocation()]]],
    'scalar row' => [fn () => ['data' => [3]]],
    'partial envelope' => [fn () => ['data' => [], 'links' => ['next' => 'page-2']]],
    'missing monetary field' => [fn () => ['data' => [array_diff_key(financeProviderAllocation(), ['available_budget' => true])]]],
    'omitted nullable field' => [fn () => ['data' => [array_diff_key(financeProviderAllocation(), ['department' => true])]]],
]);

it('shows the provider response state without disclosing payloads or secrets', function (int $status, string $message) {
    $viewer = User::factory()->create(['role' => 'fleet_manager']);
    Http::fake([FINANCE_PROVIDER_FIXTURE_URL => Http::response(
        $status === 200 ? ['data' => []] : ['message' => FINANCE_PROVIDER_FIXTURE_KEY],
        $status,
    )]);

    $this->actingAs($viewer)->get(route('cost-analysis', ['finance_fiscal_year' => '2027']))
        ->assertOk()->assertSee($message)->assertDontSee(FINANCE_PROVIDER_FIXTURE_KEY);
    Http::assertSentCount(1);
})->with([
    'empty' => [200, 'No approved Finance budgets were found'],
    'authentication' => [401, 'Finance rejected Fleet’s API credential.'],
    'authorization' => [403, 'Finance denied Fleet access to the budget data.'],
    'not found' => [404, 'The Finance budget endpoint is unavailable.'],
    'validation' => [422, 'Finance rejected the budget request.'],
    'rate limit' => [429, 'Finance budget requests are rate limited.'],
    'temporary error' => [500, 'Finance budget data is unavailable.'],
]);

it('keeps any valid-looking rows out of the UI when another row violates the contract', function () {
    $viewer = User::factory()->create(['role' => 'fleet_manager']);
    Http::fake([FINANCE_PROVIDER_FIXTURE_URL => Http::response(['data' => [
        financeProviderAllocation(),
        financeProviderAllocation(['budget_id' => 28, 'cost_center_code' => 'FLEET-02']),
    ]])]);

    $this->actingAs($viewer)->get(route('cost-analysis', ['finance_fiscal_year' => '2027']))
        ->assertOk()
        ->assertSee('Finance returned an invalid budget response.')
        ->assertDontSee('9,007,199,254,740,993.0001')
        ->assertDontSee('FLEET-02');
});
