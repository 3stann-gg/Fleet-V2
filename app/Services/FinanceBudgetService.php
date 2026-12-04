<?php

namespace App\Services;

use App\Exceptions\FinanceIntegrationException;
use App\Models\CostBudget;
use App\Models\User;
use App\Support\FinanceBudget;
use Illuminate\Support\Facades\Gate;

final class FinanceBudgetService
{
    public function __construct(
        private readonly FinanceHttpClient $client,
        private readonly FinanceBudgetProvider $provider,
    ) {}

    /** @return array{state: string, year: int, requested: bool, budgets: list<FinanceBudget>} */
    public function overview(?User $user, mixed $requestedYear): array
    {
        $overview = ['year' => now()->year, 'requested' => $requestedYear !== null, 'budgets' => []];

        if ($user === null || Gate::forUser($user)->denies('viewAny', CostBudget::class)) {
            return ['state' => 'unauthorized'] + $overview;
        }

        if (! $this->client->budgetReadEnabled()) {
            return ['state' => 'disabled'] + $overview;
        }

        if (! $this->client->budgetReadConfigured()) {
            return ['state' => 'not_configured'] + $overview;
        }

        if ($requestedYear === null) {
            return ['state' => 'ready'] + $overview;
        }

        if (! is_string($requestedYear) || preg_match('/\A[1-9][0-9]{3}\z/', $requestedYear) !== 1) {
            return ['state' => 'invalid_year'] + $overview;
        }

        $overview['year'] = (int) $requestedYear;
        try {
            $overview['budgets'] = $this->provider->listForYear($overview['year']);
        } catch (FinanceIntegrationException $failure) {
            return ['state' => $failure->errorCode] + $overview;
        }

        return ['state' => $overview['budgets'] === [] ? 'empty' : 'available'] + $overview;
    }
}
