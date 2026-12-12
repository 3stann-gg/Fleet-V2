<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Fuel Price Monitoring and Scenario Projection
    |--------------------------------------------------------------------------
    |
    | Prices come only from Fleet-recorded fuel transactions. No external price
    | provider is contacted. Projections are scenario calculations, not forecasts.
    |
    */

    'projection_periods_months' => [1, 3, 6, 12],

    'history_lookback_months' => [1, 3, 6, 12],

    /*
     * Minimum transactions before recorded history may be used as a monthly
     * consumption assumption. Every month in the lookback window must also have
     * at least one transaction.
     */
    'minimum_history_transactions' => (int) env('FLEET_FUEL_PROJECTION_MIN_TRANSACTIONS', 3),

    /*
    |--------------------------------------------------------------------------
    | Finance Budget Comparison (read-only)
    |--------------------------------------------------------------------------
    |
    | The Finance budget category that funds fuel. There is no approved mapping
    | yet, so the default is null and the budget comparison reports "not
    | configured" instead of guessing. The fiscal year is treated as the
    | calendar year Finance reports in fiscal_year.
    |
    */

    'finance_fuel_budget_category' => env('FLEET_FUEL_BUDGET_CATEGORY'),

    'finance_budget_max_age_days' => (int) env('FLEET_FUEL_BUDGET_MAX_AGE_DAYS', 7),

];
