@props(['state', 'fiscalYear' => null, 'budgets' => []])

@if($state !== 'disabled')
    <section class="cost-budget-table-section" aria-labelledby="financeBudgetHeading">
        <h4 id="financeBudgetHeading">Finance Budget Overview</h4>
        <p class="card-subtitle">Read-only allocations from Finance</p>
        @if($fiscalYear !== null && ! in_array($state, ['not_configured', 'unauthorized'], true))
            <form method="get" action="{{ route('cost-analysis') }}" class="toolbar">
                <div class="toolbar-left">
                    <label for="financeFiscalYear">Fiscal year</label>
                    <input id="financeFiscalYear" name="finance_fiscal_year" type="number" inputmode="numeric"
                           min="1000" max="9999" step="1" required value="{{ $fiscalYear }}" class="filter-select">
                </div>
                <button type="submit" class="btn-outline">Load Finance budgets</button>
            </form>
        @endif
        @if(! in_array($state, ['ready', 'available'], true))
            <p class="card-subtitle" role="status">
                {{ match ($state) {
                    'not_configured' => 'Finance budget integration is not configured.',
                    'loading' => 'Loading Finance budgets…',
                    'empty' => 'No approved Finance budgets were found for the selected year.',
                    'invalid_year' => 'Select a four-digit fiscal year.',
                    'authentication_failed' => 'Finance rejected Fleet’s API credential.',
                    'forbidden' => 'Finance denied Fleet access to the budget data.',
                    'rate_limited' => 'Finance budget requests are rate limited. Try again later.',
                    'not_found' => 'The Finance budget endpoint is unavailable.',
                    'request_rejected' => 'Finance rejected the budget request.',
                    'invalid_response', 'invalid_budget', 'redirect_rejected' => 'Finance returned an invalid budget response.',
                    'stale' => 'This Finance budget information may be out of date.',
                    'connection_failed' => 'The Finance connection failed. Try again later.',
                    'unauthorized' => 'You do not have permission to view Finance budgets.',
                    default => 'Finance budget data is unavailable.',
                } }}
            </p>
        @endif

        @if(in_array($state, ['available', 'stale'], true) && $budgets !== [])
            <div class="table-responsive" role="region" aria-labelledby="financeBudgetHeading" tabindex="0">
                <table class="fleet-table" aria-labelledby="financeBudgetHeading">
                    <thead>
                        <tr>
                            <th scope="col">Budget</th>
                            <th scope="col">Department</th>
                            <th scope="col">Budget category</th>
                            <th scope="col">Fiscal year</th>
                            <th scope="col">Cost center</th>
                            <th scope="col">Currency</th>
                            <th scope="col">Approval status</th>
                            <th scope="col">Allocated</th>
                            <th scope="col">Spent</th>
                            <th scope="col">Committed</th>
                            <th scope="col">Remaining balance</th>
                            <th scope="col">Available budget</th>
                            <th scope="col">Provider last updated</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($budgets as $budget)
                            <tr>
                                <th scope="row">{{ $budget->identifier }}</th>
                                <td>{{ $budget->department ?? 'Not provided' }}</td>
                                <td>{{ $budget->category ?? 'Not provided' }}</td>
                                <td>{{ $budget->fiscalYear }}</td>
                                <td>{{ $budget->costCenter }}</td>
                                <td>{{ $budget->currency }}</td>
                                <td>{{ $budget->approvalStatus ?? 'Not provided' }}</td>
                                <td>{{ $budget->formatAmount($budget->allocated) }}</td>
                                <td>{{ $budget->formatAmount($budget->spent) }}</td>
                                <td>{{ $budget->formatAmount($budget->committed) }}</td>
                                <td>{{ $budget->formatAmount($budget->remaining) }}</td>
                                <td>{{ $budget->formatAmount($budget->available) }}</td>
                                <td>
                                    @if($budget->asOf)
                                        <time datetime="{{ $budget->asOf->format('Y-m-d\TH:i:s.uP') }}">{{ $budget->asOf->format('Y-m-d H:i:s P') }}</time>
                                    @else
                                        Not provided
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endif
