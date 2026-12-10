<?php

namespace App\Services;

use App\Models\User;
use App\Support\FinanceBudget;
use Carbon\CarbonImmutable;

/**
 * Read-only comparison of a fuel scenario with the Finance budget.
 *
 * It reuses the existing FinanceBudgetService (the only budget source of truth) and Finance's own
 * definitions: "available" is Finance's available budget, which Finance reports after spent and
 * committed amounts, so committed spending is never subtracted a second time. The comparison is
 * only made when a fuel budget category is configured, exactly one matching approved PHP budget
 * exists for the projection's fiscal year, the whole projection falls inside that year, and the
 * Finance data is fresh. It is always "conditional": Fleet cannot tell whether projected fuel is
 * already part of Finance's committed amount. Nothing is written to Finance.
 */
class FuelBudgetImpactService
{
    public function __construct(private FinanceBudgetService $budgets) {}

    /**
     * @param  array<string, mixed>|null  $period  A projection period from FuelCostProjectionService.
     * @return array<string, mixed>
     */
    public function compare(?User $user, ?array $period, bool $requested): array
    {
        if (! $requested) {
            return $this->unavailable('not_requested', 'Budget comparison was not requested; Finance was not contacted.');
        }

        if ($period === null) {
            return $this->unavailable('no_projection', 'No projection is available to compare.');
        }

        $category = config('fleet_fuel_analytics.finance_fuel_budget_category');

        if (! is_string($category) || trim($category) === '') {
            return $this->unavailable('not_configured', 'No Finance budget category is approved for fuel, so no budget comparison is made.');
        }

        $start = CarbonImmutable::parse($period['start_date']);
        $end = CarbonImmutable::parse($period['end_date']);

        if ($start->year !== $end->year) {
            return $this->unavailable('incompatible_period', 'The projection spans more than one fiscal year; it is not compared with a single-year budget.');
        }

        $overview = $this->budgets->overview($user, (string) $start->year);

        if ($overview['state'] !== 'available') {
            return $this->unavailable($overview['state'], 'Finance budget data is not available ('.$overview['state'].'). Local fuel analytics are unaffected.');
        }

        $matches = array_values(array_filter(
            $overview['budgets'],
            fn (FinanceBudget $budget): bool => $budget->category !== null
                && strcasecmp(trim($budget->category), trim($category)) === 0
                && $budget->currency === 'PHP'
                && $budget->fiscalYear === $start->year,
        ));

        if (count($matches) !== 1) {
            return $this->unavailable(
                $matches === [] ? 'no_matching_budget' : 'ambiguous_budget',
                $matches === [] ? 'No approved Finance budget matches the fuel category for '.$start->year.'.' : 'More than one Finance budget matches the fuel category; no comparison is made.',
            );
        }

        $budget = $matches[0];
        $maxAge = (int) config('fleet_fuel_analytics.finance_budget_max_age_days', 7);

        if ($budget->asOf === null || CarbonImmutable::instance($budget->asOf)->lessThan(now()->subDays($maxAge))) {
            return $this->unavailable('stale', 'The Finance budget figures are older than '.$maxAge.' day(s) or undated.');
        }

        if ($budget->available === null) {
            return $this->unavailable('incomplete', 'Finance did not provide an available budget amount.');
        }

        $available = bcadd($budget->available, '0', 2);
        $baseline = (string) $period['baseline_projected_expense'];
        $scenario = (string) $period['scenario_projected_expense'];

        return [
            'state' => 'conditional',
            'reason' => 'Conditional: assumes the projected fuel expense is new spending not already included in Finance committed amounts.',
            'budget' => [
                'identifier' => $budget->identifier,
                'category' => $budget->category,
                'fiscal_year' => $budget->fiscalYear,
                'currency' => $budget->currency,
                'allocated' => $budget->allocated,
                'spent' => $budget->spent,
                'committed' => $budget->committed,
                'remaining' => $budget->remaining,
                'available' => $budget->available,
                'as_of' => $budget->asOf?->format(DATE_ATOM),
            ],
            'baseline_projected_expense' => $baseline,
            'scenario_projected_expense' => $scenario,
            'additional_projected_expense' => (string) $period['additional_projected_expense'],
            'available_after_baseline' => bcsub($available, $baseline, 2),
            'available_after_scenario' => bcsub($available, $scenario, 2),
            'scenario_shortfall' => bccomp($scenario, $available, 2) > 0 ? bcsub($scenario, $available, 2) : '0.00',
        ];
    }

    /** @return array{state: string, reason: string} */
    private function unavailable(string $state, string $reason): array
    {
        return ['state' => $state, 'reason' => $reason];
    }
}
