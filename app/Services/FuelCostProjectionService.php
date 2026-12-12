<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/**
 * Scenario-based fuel cost projection. This is arithmetic on stated assumptions, not a forecast,
 * an AI prediction or a statement about future market prices.
 *
 *   projected unit price        = baseline unit price + increase (per litre), or
 *                                 baseline unit price x (1 + increase% / 100)
 *   expected quantity           = monthly litres x months
 *   baseline projected expense  = expected quantity x baseline unit price
 *   scenario projected expense  = expected quantity x projected unit price
 *   additional projected expense = scenario - baseline
 *   percentage cost change      = additional / baseline x 100 (only when baseline > 0)
 *
 * Money uses bcmath and rounds half-up to centavos. Nothing is persisted.
 */
class FuelCostProjectionService
{
    public function __construct(private FuelPriceAnalyticsService $prices) {}

    /**
     * @param  array{fuel_type: string, baseline_source: string, baseline_price?: string|float|null, consumption_source: string, monthly_liters?: string|float|null, lookback_months?: int|null, increase_type: string, increase_value: string|float, months: int, vehicle_id?: int|null, vehicle_type?: string|null, powertrain_type?: string|null}  $input
     * @return array<string, mixed>
     */
    public function project(array $input, ?CarbonImmutable $asOf = null): array
    {
        $asOf ??= CarbonImmutable::now((string) config('app.timezone'))->startOfDay();
        $filters = array_filter([
            'vehicle_id' => $input['vehicle_id'] ?? null,
            'vehicle_type' => $input['vehicle_type'] ?? null,
            'powertrain_type' => $input['powertrain_type'] ?? null,
        ]);
        $lookback = (int) ($input['lookback_months'] ?? 3);
        $window = $this->historyWindow($asOf, $lookback);
        $history = $this->prices->totals($input['fuel_type'], $window['start_date'], $window['end_date'], $filters);

        $baseline = $this->baseline($input, $asOf, $history, $window, $filters);
        $consumption = $this->consumption($input, $history, $window, $lookback);
        $limitations = [
            'Scenario calculation from the stated assumptions. It is not a forecast, an AI prediction or a guaranteed future price.',
            'Recorded prices are Fleet transaction prices, not live national market prices.',
        ];

        $response = [
            'method' => 'scenario',
            'fuel_type' => $input['fuel_type'],
            'as_of_date' => $asOf->toDateString(),
            'filters' => $filters,
            'baseline' => $baseline,
            'consumption' => $consumption,
            'assumption' => [
                'increase_type' => $input['increase_type'],
                'increase_value' => $this->decimal($input['increase_value'], 2),
                'label' => $input['increase_type'] === 'percent'
                    ? 'User-defined price change of '.$this->decimal($input['increase_value'], 2).'%'
                    : 'User-defined price change of PHP '.$this->decimal($input['increase_value'], 2).' per litre',
            ],
            'historical_actual' => [
                'label' => 'Actual recorded expense (not projected)',
                'start_date' => $window['start_date'],
                'end_date' => $window['end_date'],
                'record_count' => $history['record_count'],
                'total_liters' => $history['liters_centis'] / 100,
                'total_expenditure' => $history['cost_cents'] / 100,
            ],
            'limitations' => $limitations,
        ];

        if ($baseline['price'] === null || $consumption['monthly_liters'] === null) {
            return $response + [
                'status' => 'unavailable',
                'reason' => $baseline['reason'] ?? $consumption['reason'],
                'selected' => null,
                'periods' => [],
            ];
        }

        $projectedPrice = $this->projectedPrice($baseline['price'], $input['increase_type'], (string) $input['increase_value']);

        if (bccomp($projectedPrice, '0', 2) <= 0) {
            return $response + [
                'status' => 'unavailable',
                'reason' => 'The assumed price change would make the projected unit price zero or negative.',
                'selected' => null,
                'periods' => [],
            ];
        }

        $periods = collect(config('fleet_fuel_analytics.projection_periods_months', [1, 3, 6, 12]))
            ->map(fn (int $months): array => $this->period($months, $consumption['monthly_liters'], $baseline['price'], $projectedPrice, $asOf))
            ->values();

        return $response + [
            'status' => 'available',
            'reason' => null,
            'projected_unit_price' => $projectedPrice,
            'selected' => $this->period((int) $input['months'], $consumption['monthly_liters'], $baseline['price'], $projectedPrice, $asOf),
            'periods' => $periods->all(),
        ];
    }

    /**
     * The last N complete calendar months before the current month. The current, incomplete month
     * is never used as a consumption sample.
     *
     * @return array{start_date: string, end_date: string, months: list<string>}
     */
    public function historyWindow(CarbonImmutable $asOf, int $lookbackMonths): array
    {
        $end = $asOf->startOfMonth()->subDay();
        $start = $asOf->startOfMonth()->subMonthsNoOverflow($lookbackMonths);
        $months = [];

        for ($cursor = $start; $cursor->lessThanOrEqualTo($end); $cursor = $cursor->addMonthNoOverflow()) {
            $months[] = $cursor->format('Y-m');
        }

        return ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'months' => $months];
    }

    /**
     * The projection starts on the first day of the next month and spans whole months.
     *
     * @return array{start_date: string, end_date: string}
     */
    public function projectionWindow(CarbonImmutable $asOf, int $months): array
    {
        $start = $asOf->startOfMonth()->addMonthNoOverflow();

        return [
            'start_date' => $start->toDateString(),
            'end_date' => $start->addMonthsNoOverflow($months)->subDay()->toDateString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $history
     * @param  array<string, mixed>  $window
     * @param  array<string, mixed>  $filters
     * @return array{source: string, label: string, price: ?string, reason: ?string, details: array<string, mixed>}
     */
    private function baseline(array $input, CarbonImmutable $asOf, array $history, array $window, array $filters): array
    {
        return match ($input['baseline_source']) {
            'manual' => [
                'source' => 'manual',
                'label' => 'User-defined baseline price (assumption)',
                'price' => $this->decimal($input['baseline_price'], 2),
                'reason' => null,
                'details' => [],
            ],
            'volume_weighted' => $history['liters_centis'] > 0
                ? [
                    'source' => 'volume_weighted',
                    'label' => 'Volume-weighted average recorded price, '.$window['start_date'].' to '.$window['end_date'],
                    'price' => $this->decimal(bcdiv((string) $history['cost_cents'], (string) $history['liters_centis'], 6), 2),
                    'reason' => null,
                    'details' => ['record_count' => $history['record_count']],
                ]
                : $this->missingBaseline('No recorded '.$input['fuel_type'].' transactions between '.$window['start_date'].' and '.$window['end_date'].' to average.'),
            default => ($latest = $this->prices->latestPrice($input['fuel_type'], $asOf->toDateString(), $filters)) !== null
                ? [
                    'source' => 'latest_recorded',
                    'label' => 'Latest recorded price ('.$latest['date'].')',
                    'price' => $latest['price'],
                    'reason' => null,
                    'details' => $latest,
                ]
                : $this->missingBaseline('No recorded '.$input['fuel_type'].' price exists; a baseline price is not assumed.'),
        };
    }

    /** @return array{source: string, label: string, price: null, reason: string, details: array<string, mixed>} */
    private function missingBaseline(string $reason): array
    {
        return ['source' => 'unavailable', 'label' => 'Not available', 'price' => null, 'reason' => $reason, 'details' => []];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $history
     * @param  array<string, mixed>  $window
     * @return array{source: string, label: string, monthly_liters: ?string, reason: ?string, coverage: array<string, mixed>}
     */
    private function consumption(array $input, array $history, array $window, int $lookback): array
    {
        if ($input['consumption_source'] === 'manual') {
            return [
                'source' => 'manual',
                'label' => 'User-defined monthly consumption (assumption)',
                'monthly_liters' => $this->decimal($input['monthly_liters'], 2),
                'reason' => null,
                'coverage' => [],
            ];
        }

        $coveredMonths = array_values(array_intersect($window['months'], array_keys($history['months'])));
        $coverage = [
            'start_date' => $window['start_date'],
            'end_date' => $window['end_date'],
            'months_in_window' => count($window['months']),
            'months_with_transactions' => count($coveredMonths),
            'record_count' => $history['record_count'],
            'total_liters' => $history['liters_centis'] / 100,
        ];
        $minimum = (int) config('fleet_fuel_analytics.minimum_history_transactions', 3);

        $reason = match (true) {
            $history['record_count'] === 0 => 'No recorded transactions in the last '.$lookback.' complete month(s); consumption is not assumed.',
            count($coveredMonths) < count($window['months']) => 'Only '.count($coveredMonths).' of '.count($window['months']).' complete month(s) have transactions. Incomplete history is not used as a monthly average.',
            $history['record_count'] < $minimum => 'Only '.$history['record_count'].' transaction(s) recorded; at least '.$minimum.' are needed for a historical average.',
            default => null,
        };

        return [
            'source' => 'historical',
            'label' => 'Average monthly litres recorded, '.$window['start_date'].' to '.$window['end_date'].' (purchases, not measured consumption)',
            'monthly_liters' => $reason === null
                ? $this->decimal(bcdiv((string) $history['liters_centis'], (string) (count($window['months']) * 100), 6), 2)
                : null,
            'reason' => $reason,
            'coverage' => $coverage,
        ];
    }

    private function projectedPrice(string $baseline, string $type, string $value): string
    {
        $value = $this->decimal($value, 4);

        return $type === 'percent'
            ? $this->decimal(bcmul($baseline, bcadd('1', bcdiv($value, '100', 8), 8), 8), 2)
            : $this->decimal(bcadd($baseline, $value, 8), 2);
    }

    /** @return array<string, mixed> */
    private function period(int $months, string $monthlyLiters, string $baselinePrice, string $projectedPrice, CarbonImmutable $asOf): array
    {
        $quantity = bcmul($monthlyLiters, (string) $months, 2);
        $baselineExpense = $this->decimal(bcmul($quantity, $baselinePrice, 8), 2);
        $scenarioExpense = $this->decimal(bcmul($quantity, $projectedPrice, 8), 2);
        $additional = bcsub($scenarioExpense, $baselineExpense, 2);

        return [
            'months' => $months,
            ...$this->projectionWindow($asOf, $months),
            'expected_liters' => $quantity,
            'baseline_unit_price' => $baselinePrice,
            'projected_unit_price' => $projectedPrice,
            'baseline_projected_expense' => $baselineExpense,
            'scenario_projected_expense' => $scenarioExpense,
            'additional_projected_expense' => $additional,
            'percent_cost_change' => bccomp($baselineExpense, '0', 2) > 0
                ? $this->decimal(bcmul(bcdiv($additional, $baselineExpense, 10), '100', 10), 2)
                : null,
        ];
    }

    /** Round half away from zero to the given scale, using decimal strings. */
    private function decimal(mixed $value, int $scale): string
    {
        $text = is_float($value) ? sprintf('%.8F', $value) : trim((string) $value);

        if (preg_match('/\A-?\d+(\.\d+)?\z/', $text) !== 1) {
            throw new \InvalidArgumentException('A decimal value is required.');
        }

        $offset = '0.'.str_repeat('0', $scale).'5';

        return bcadd($text, str_starts_with($text, '-') ? '-'.$offset : $offset, $scale);
    }
}
