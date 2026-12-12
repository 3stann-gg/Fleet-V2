<?php

namespace App\Services;

use App\Models\FuelLog;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Historical fuel price monitoring from Fleet-recorded fuel transactions.
 *
 * Each fuel type is a separate series: diesel and gasoline grades are never combined. Dates are
 * transaction dates (fuel_logs.date), not record creation dates. Sums use integer centavos and
 * centilitres so totals do not drift. Two averages are reported and labelled:
 *  - simple average: mean of the recorded unit prices (each transaction weighs the same);
 *  - volume-weighted average: total expenditure / total litres (what a litre actually cost).
 */
class FuelPriceAnalyticsService
{
    public const SOURCE_NOTE = 'Fleet-recorded fuel transaction prices. These are not live or national market prices.';

    /**
     * @param  array{start_date: string, end_date: string, vehicle_id?: int|null, vehicle_type?: string|null, powertrain_type?: string|null, fuel_type?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function analyze(array $filters): array
    {
        $rows = $this->transactions($filters)->get(['fuel_logs.id', 'fuel_logs.fuel_type', 'fuel_logs.fuel_amount', 'fuel_logs.cost_per_liter', 'fuel_logs.cost', 'fuel_logs.date', 'fuel_logs.refuel_time']);

        $series = collect(array_keys(FuelLog::FUEL_FAMILIES))
            ->filter(fn (string $type): bool => empty($filters['fuel_type']) || $filters['fuel_type'] === $type)
            ->map(fn (string $type): array => $this->series($type, $rows->where('fuel_type', $type)->values()))
            ->values();

        return [
            'filters' => $filters,
            'source' => self::SOURCE_NOTE,
            'basis' => [
                'date' => 'Transaction date',
                'simple_average' => 'Mean of recorded unit prices; every transaction counts equally.',
                'volume_weighted_average' => 'Total recorded expenditure divided by total litres purchased.',
                'price_change' => 'Latest recorded unit price minus the earliest recorded unit price in the selected period.',
            ],
            'fuel_types' => $series->all(),
        ];
    }

    /**
     * Latest recorded unit price for a fuel type on or before a date, or null when none exists.
     *
     * @param  array<string, mixed>  $filters
     * @return array{price: string, date: string, fuel_log_id: int}|null
     */
    public function latestPrice(string $fuelType, string $onOrBefore, array $filters = []): ?array
    {
        $row = $this->baseQuery($filters)
            ->where('fuel_logs.fuel_type', $fuelType)
            ->where('fuel_logs.date', '<=', $onOrBefore)
            ->orderByDesc('fuel_logs.date')
            ->orderByDesc('fuel_logs.refuel_time')
            ->orderByDesc('fuel_logs.id')
            ->first(['fuel_logs.id', 'fuel_logs.cost_per_liter', 'fuel_logs.date']);

        return $row === null ? null : [
            'price' => number_format((float) $row->cost_per_liter, 2, '.', ''),
            'date' => CarbonImmutable::parse($row->date)->toDateString(),
            'fuel_log_id' => (int) $row->id,
        ];
    }

    /**
     * Totals for one fuel type over an inclusive date range, grouped by calendar month.
     *
     * @param  array<string, mixed>  $filters
     * @return array{record_count: int, liters_centis: int, cost_cents: int, months: array<string, array{record_count: int, liters_centis: int, cost_cents: int}>}
     */
    public function totals(string $fuelType, string $startDate, string $endDate, array $filters = []): array
    {
        $rows = $this->transactions([...$filters, 'start_date' => $startDate, 'end_date' => $endDate, 'fuel_type' => $fuelType])
            ->get(['fuel_logs.fuel_amount', 'fuel_logs.cost', 'fuel_logs.date']);
        $months = [];

        foreach ($rows as $row) {
            $month = CarbonImmutable::parse($row->date)->format('Y-m');
            $months[$month] ??= ['record_count' => 0, 'liters_centis' => 0, 'cost_cents' => 0];
            $months[$month]['record_count']++;
            $months[$month]['liters_centis'] += $this->centis($row->fuel_amount);
            $months[$month]['cost_cents'] += $this->centis($row->cost);
        }

        ksort($months);

        return [
            'record_count' => $rows->count(),
            'liters_centis' => array_sum(array_column($months, 'liters_centis')),
            'cost_cents' => array_sum(array_column($months, 'cost_cents')),
            'months' => $months,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function transactions(array $filters): Builder
    {
        return $this->baseQuery($filters)
            ->when($filters['fuel_type'] ?? null, fn (Builder $query, string $type) => $query->where('fuel_logs.fuel_type', $type))
            ->whereBetween('fuel_logs.date', [$filters['start_date'], $filters['end_date']])
            ->orderBy('fuel_logs.date')
            ->orderBy('fuel_logs.refuel_time')
            ->orderBy('fuel_logs.id');
    }

    /**
     * Valid priced liquid-fuel transactions only: missing or zero prices and quantities are excluded,
     * never treated as zero-priced fuel.
     *
     * @param  array<string, mixed>  $filters
     */
    private function baseQuery(array $filters): Builder
    {
        $vehicleTable = (new Vehicle)->getTable();

        return FuelLog::query()
            ->join($vehicleTable, "{$vehicleTable}.id", '=', 'fuel_logs.vehicle_id')
            ->whereIn('fuel_logs.fuel_type', array_keys(FuelLog::FUEL_FAMILIES))
            ->where('fuel_logs.cost_per_liter', '>', 0)
            ->where('fuel_logs.fuel_amount', '>', 0)
            ->when($filters['vehicle_id'] ?? null, fn (Builder $query, int $id) => $query->where('fuel_logs.vehicle_id', $id))
            ->when($filters['vehicle_type'] ?? null, fn (Builder $query, string $type) => $query->where("{$vehicleTable}.vehicle_type", $type))
            ->when($filters['powertrain_type'] ?? null, fn (Builder $query, string $type) => $query->where("{$vehicleTable}.powertrain_type", $type));
    }

    /**
     * @param  Collection<int, FuelLog>  $rows
     * @return array<string, mixed>
     */
    private function series(string $fuelType, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [
                'fuel_type' => $fuelType,
                'record_count' => 0,
                'status' => 'No recorded transactions',
                'reason' => 'No priced transactions for this fuel type in the selected period.',
                'latest_price' => null,
                'earliest_price' => null,
                'simple_average_price' => null,
                'volume_weighted_average_price' => null,
                'minimum_price' => null,
                'maximum_price' => null,
                'price_change' => null,
                'price_change_percent' => null,
                'direction' => null,
                'total_liters' => 0.0,
                'total_expenditure' => 0.0,
                'monthly' => [],
            ];
        }

        $prices = $rows->map(fn (FuelLog $row): int => $this->centis($row->cost_per_liter));
        $litersCentis = (int) $rows->sum(fn (FuelLog $row): int => $this->centis($row->fuel_amount));
        $costCents = (int) $rows->sum(fn (FuelLog $row): int => $this->centis($row->cost));
        $earliest = $prices->first();
        $latest = $prices->last();
        $change = $latest - $earliest;

        $monthly = $rows->groupBy(fn (FuelLog $row): string => $row->date->format('Y-m'))
            ->map(function (Collection $monthRows, string $month): array {
                $liters = (int) $monthRows->sum(fn (FuelLog $row): int => $this->centis($row->fuel_amount));
                $cost = (int) $monthRows->sum(fn (FuelLog $row): int => $this->centis($row->cost));

                return [
                    'month' => $month,
                    'record_count' => $monthRows->count(),
                    'total_liters' => $liters / 100,
                    'total_expenditure' => $cost / 100,
                    'volume_weighted_average_price' => $liters > 0 ? round($cost / $liters, 2) : null,
                ];
            })
            ->sortKeys()
            ->values();

        return [
            'fuel_type' => $fuelType,
            'record_count' => $rows->count(),
            'status' => $rows->count() === 1 ? 'Single transaction' : 'Available',
            'reason' => $rows->count() === 1 ? 'Only one transaction: no price change can be measured.' : null,
            'latest_price' => $latest / 100,
            'latest_price_date' => $rows->last()->date->toDateString(),
            'earliest_price' => $earliest / 100,
            'earliest_price_date' => $rows->first()->date->toDateString(),
            'simple_average_price' => round($prices->sum() / $prices->count() / 100, 2),
            'volume_weighted_average_price' => $litersCentis > 0 ? round($costCents / $litersCentis, 2) : null,
            'minimum_price' => $prices->min() / 100,
            'maximum_price' => $prices->max() / 100,
            'price_change' => $change / 100,
            'price_change_percent' => $earliest > 0 ? round($change / $earliest * 100, 2) : null,
            'direction' => match ($change <=> 0) {
                1 => 'Increase',
                -1 => 'Decrease',
                default => 'No change',
            },
            'total_liters' => $litersCentis / 100,
            'total_expenditure' => $costCents / 100,
            'monthly' => $monthly->all(),
        ];
    }

    private function centis(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }
}
