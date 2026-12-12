<?php

namespace App\Services;

use App\Models\FuelLog;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Fuel efficiency from refuelling records.
 *
 * Two clearly separated metrics:
 *  - Estimated (legacy): distance since the previous fill divided by the litres bought at this fill.
 *    It assumes every fill tops the tank up, so it is an estimate, not measured consumption.
 *  - Measured full-to-full: between two consecutive fills confirmed as full tanks, distance is the
 *    odometer difference and fuel consumed is every litre added after the first full fill up to and
 *    including the second (intervening partial fills included). Any intervening fill with an
 *    unrecorded fill state, a missing chronology or out-of-order odometer voids the interval.
 *
 * Units: kilometres (km), litres (L), km/L, and L/100 km = litres / km x 100.
 */
class FuelEfficiencyService
{
    private const DECLINING_ADVISORY = 'Fuel efficiency has decreased compared with recent valid records. Review vehicle, route, load, traffic, and maintenance conditions.';

    /**
     * Add dynamically calculated interval metrics to the supplied fuel logs.
     *
     * @param  Collection<int, FuelLog>  $fuelLogs
     * @return array{fuelLogs: Collection<int, FuelLog>, summary: array<string, float|int|null>}
     */
    public function analyze(Collection $fuelLogs): array
    {
        $analysis = $this->analyzeWithComparisonContext($fuelLogs);

        return ['fuelLogs' => $analysis['fuelLogs'], 'summary' => $analysis['summary']];
    }

    /**
     * Comparison records are separate from legacy response attributes. A restricted
     * interval requires an owned accepted anchor with no intervening foreign row.
     * Foreign context may invalidate an interval but never supplies its distance.
     *
     * @param  Collection<int, FuelLog>  $fuelLogs
     * @return array{fuelLogs: Collection<int, FuelLog>, summary: array<string, float|int|null>, comparisonRecords: Collection<int, array{date: string, cost: string, fuel_amount: string, distance_km: float|null}>}
     */
    public function analyzeWithComparisonContext(Collection $fuelLogs, ?int $driverId = null): array
    {
        if ($fuelLogs->isEmpty()) {
            return [
                'fuelLogs' => $fuelLogs,
                'summary' => $this->emptySummary(),
                'comparisonRecords' => collect(),
            ];
        }

        $vehicleIds = $fuelLogs->pluck('vehicle_id')->filter()->unique()->values();

        /** @var EloquentCollection<int, FuelLog> $history */
        $history = FuelLog::query()
            ->with('vehicle:id,powertrain_type,fuel_type')
            ->whereIn('vehicle_id', $vehicleIds)
            ->orderBy('date')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get([
                'id',
                'vehicle_id',
                'driver_id',
                'fuel_amount',
                'fill_type',
                'odometer',
                'date',
                'refuel_time',
                'created_at',
            ]);

        [$metrics, $comparisonDistances] = $this->buildMetrics($history, $driverId);
        $measured = $this->buildMeasuredMetrics($history, $driverId);
        $metrics = $metrics->map(fn (array $values, int $id): array => [...$values, ...$measured->get($id, $this->measuredUnavailable('Fill-state data is unavailable.'))]);

        $fuelLogs->each(function (FuelLog $fuelLog) use ($metrics): void {
            $this->applyMetrics($fuelLog, $metrics->get($fuelLog->id, [...$this->unavailableMetrics(), ...$this->measuredUnavailable('Fill-state data is unavailable.')]));
        });

        return [
            'fuelLogs' => $fuelLogs,
            'summary' => $this->summarize($fuelLogs),
            'comparisonRecords' => $fuelLogs
                ->filter(fn (FuelLog $log): bool => $driverId === null || (int) $log->driver_id === $driverId)
                ->map(fn (FuelLog $log): array => [
                    'date' => $log->date?->format('Y-m-d') ?? '',
                    'cost' => (string) $log->cost,
                    'fuel_amount' => (string) $log->fuel_amount,
                    'distance_km' => $comparisonDistances->get($log->id),
                ])->values(),
        ];
    }

    public function enrich(FuelLog $fuelLog): FuelLog
    {
        /** @var FuelLog $enriched */
        $enriched = $this->analyze(collect([$fuelLog]))['fuelLogs']->first();

        return $enriched;
    }

    /**
     * @param  Collection<int, FuelLog>  $fuelLogs
     * @return array{total_liters_recorded: float, total_fuel_cost: float, latest_valid_estimated_efficiency_km_per_liter: float|null, aggregate_estimated_efficiency_km_per_liter: float|null, valid_efficiency_interval_count: int, total_valid_interval_distance_km: float, liters_in_valid_intervals: float}
     */
    public function summarize(Collection $fuelLogs): array
    {
        $validLogs = $fuelLogs->filter(
            fn (FuelLog $fuelLog): bool => $fuelLog->getAttribute('estimated_fuel_efficiency_km_per_liter') !== null
        );
        $validDistance = (float) $validLogs->sum(
            fn (FuelLog $fuelLog): float => (float) $fuelLog->getAttribute('distance_since_previous_fuel_log_km')
        );
        $validLiters = (float) $validLogs->sum(
            fn (FuelLog $fuelLog): float => (float) $fuelLog->fuel_amount
        );
        $measuredLogs = $fuelLogs->filter(
            fn (FuelLog $fuelLog): bool => $fuelLog->getAttribute('measured_full_to_full_km_per_liter') !== null
        );
        $measuredDistance = (float) $measuredLogs->sum(fn (FuelLog $fuelLog): float => (float) $fuelLog->getAttribute('measured_interval_distance_km'));
        $measuredLiters = (float) $measuredLogs->sum(fn (FuelLog $fuelLog): float => (float) $fuelLog->getAttribute('measured_interval_liters'));
        $latestValid = $validLogs
            ->pipe(fn (Collection $logs): Collection => $this->chronologically($logs))
            ->last();

        return [
            'total_liters_recorded' => round((float) $fuelLogs->sum('fuel_amount'), 2),
            'total_fuel_cost' => round((float) $fuelLogs->sum('cost'), 2),
            'latest_valid_estimated_efficiency_km_per_liter' => $latestValid
                ? (float) $latestValid->getAttribute('estimated_fuel_efficiency_km_per_liter')
                : null,
            'aggregate_estimated_efficiency_km_per_liter' => $validLiters > 0
                ? round($validDistance / $validLiters, 2)
                : null,
            'valid_efficiency_interval_count' => $validLogs->count(),
            'total_valid_interval_distance_km' => round($validDistance, 2),
            'liters_in_valid_intervals' => round($validLiters, 2),
            'aggregate_estimated_consumption_l_per_100km' => $validDistance > 0 ? round($validLiters / $validDistance * 100, 2) : null,
            'measured_full_to_full_interval_count' => $measuredLogs->count(),
            'measured_full_to_full_distance_km' => round($measuredDistance, 2),
            'measured_full_to_full_liters' => round($measuredLiters, 2),
            'aggregate_measured_km_per_liter' => $measuredLiters > 0 ? round($measuredDistance / $measuredLiters, 2) : null,
            'aggregate_measured_l_per_100km' => $measuredDistance > 0 ? round($measuredLiters / $measuredDistance * 100, 2) : null,
        ];
    }

    /**
     * Measured full-to-full intervals, keyed by the closing full-tank fuel log.
     *
     * @param  Collection<int, FuelLog>  $history
     * @return Collection<int, array<string, float|int|string|null>>
     */
    private function buildMeasuredMetrics(Collection $history, ?int $driverId): Collection
    {
        $metrics = collect();

        foreach ($history->groupBy('vehicle_id') as $vehicleLogs) {
            $anchorOdometer = null;
            $litersCentis = 0;
            $fillCount = 0;
            $problem = null;
            $previousOdometer = null;

            foreach ($this->chronologically($vehicleLogs) as $fuelLog) {
                if (! $fuelLog->vehicle || ! $fuelLog->vehicle->supportsLiquidFuel()) {
                    $metrics->put($fuelLog->id, $this->measuredUnavailable('Liquid-fuel efficiency is not applicable to this vehicle.', 'Not Applicable'));

                    continue;
                }

                $odometer = $fuelLog->odometer === null ? null : (float) $fuelLog->odometer;
                $owned = $driverId === null || (int) $fuelLog->driver_id === $driverId;

                if ($anchorOdometer === null) {
                    $metrics->put($fuelLog->id, $this->measuredUnavailable(match (true) {
                        $fuelLog->fill_type === null => 'Fill state was not recorded for this transaction.',
                        $fuelLog->fill_type === 'partial' => 'Partial fill without an earlier confirmed full-tank fill.',
                        $odometer === null => 'Missing odometer reading.',
                        default => 'First confirmed full-tank fill: it starts the next measured interval.',
                    }));

                    if ($fuelLog->fill_type === 'full' && $odometer !== null && $owned) {
                        [$anchorOdometer, $litersCentis, $fillCount, $problem, $previousOdometer] = [$odometer, 0, 0, null, $odometer];
                    }

                    continue;
                }

                $litersCentis += (int) round((float) $fuelLog->fuel_amount * 100);
                $fillCount++;

                $problem ??= match (true) {
                    ! $owned => 'The interval includes another driver\'s fill.',
                    $fuelLog->fill_type === null => 'An intervening fill has no recorded fill state.',
                    $odometer !== null && $previousOdometer !== null && $odometer < $previousOdometer => 'Odometer readings in this interval are out of order.',
                    default => null,
                };
                $previousOdometer = $odometer ?? $previousOdometer;

                if ($fuelLog->fill_type !== 'full') {
                    $metrics->put($fuelLog->id, $this->measuredUnavailable(
                        $fuelLog->fill_type === 'partial'
                            ? 'Partial fill: its litres count toward the next full-to-full interval.'
                            : 'Fill state was not recorded for this transaction.'
                    ));

                    continue;
                }

                $distance = $odometer === null ? null : $odometer - $anchorOdometer;
                $reason = $problem ?? match (true) {
                    $odometer === null => 'Missing odometer reading at the closing full-tank fill.',
                    $distance <= 0 => 'No positive distance between the full-tank fills.',
                    $litersCentis <= 0 => 'No fuel recorded in the interval.',
                    default => null,
                };

                $metrics->put($fuelLog->id, $reason !== null
                    ? $this->measuredUnavailable($reason)
                    : [
                        'measured_full_to_full_km_per_liter' => round($distance / ($litersCentis / 100), 2),
                        'measured_full_to_full_l_per_100km' => round(($litersCentis / 100) / $distance * 100, 2),
                        'measured_interval_distance_km' => round($distance, 2),
                        'measured_interval_liters' => $litersCentis / 100,
                        'measured_interval_fill_count' => $fillCount,
                        'measured_efficiency_status' => 'Measured',
                        'measured_efficiency_reason' => null,
                    ]);

                [$anchorOdometer, $litersCentis, $fillCount, $problem, $previousOdometer] = $odometer !== null && $owned
                    ? [$odometer, 0, 0, null, $odometer]
                    : [null, 0, 0, null, null];
            }
        }

        return $metrics;
    }

    /** @return array<string, float|int|string|null> */
    private function measuredUnavailable(string $reason, string $status = 'Unavailable'): array
    {
        return [
            'measured_full_to_full_km_per_liter' => null,
            'measured_full_to_full_l_per_100km' => null,
            'measured_interval_distance_km' => null,
            'measured_interval_liters' => null,
            'measured_interval_fill_count' => null,
            'measured_efficiency_status' => $status,
            'measured_efficiency_reason' => $reason,
        ];
    }

    /**
     * @param  Collection<int, FuelLog>  $history
     * @return array{0: Collection<int, array<string, float|int|string|null>>, 1: Collection<int, float>}
     */
    private function buildMetrics(Collection $history, ?int $driverId): array
    {
        $metrics = collect();
        $comparisonDistances = collect();

        foreach ($history->groupBy('vehicle_id') as $vehicleLogs) {
            $previousOdometer = null;
            $previousValidEfficiency = null;
            $authorizedContext = false;

            foreach ($this->chronologically($vehicleLogs) as $fuelLog) {
                $owned = $driverId === null || (int) $fuelLog->driver_id === $driverId;
                if (! $owned) {
                    $authorizedContext = false;
                }

                $vehicle = $fuelLog->vehicle;

                if (! $vehicle || ! $vehicle->supportsLiquidFuel()) {
                    $metrics->put($fuelLog->id, $this->notApplicableMetrics());

                    continue;
                }

                $odometer = $fuelLog->odometer === null ? null : (float) $fuelLog->odometer;
                $liters = (float) $fuelLog->fuel_amount;

                if ($odometer === null || $liters <= 0) {
                    $metrics->put($fuelLog->id, $this->unavailableMetrics(
                        $odometer === null ? 'Missing odometer reading.' : 'Fuel liters must be greater than zero.'
                    ));

                    continue;
                }

                if ($previousOdometer === null) {
                    $metrics->put($fuelLog->id, $this->unavailableMetrics('No previous valid same-vehicle fuel log.'));
                    $previousOdometer = $odometer;
                    $authorizedContext = $owned;

                    continue;
                }

                if ($odometer < $previousOdometer) {
                    $metrics->put($fuelLog->id, $this->unavailableMetrics('Odometer reading is lower than the previous valid same-vehicle fuel log.'));

                    continue;
                }

                $distance = $odometer - $previousOdometer;
                $previousOdometer = $odometer;
                $authorizedInterval = $owned && $authorizedContext;
                $authorizedContext = $owned;

                if ($fuelLog->fill_type === 'partial') {
                    $metrics->put($fuelLog->id, $this->unavailableMetrics('Partial fill: the litres added do not represent fuel used since the previous fill.'));

                    continue;
                }

                if ($distance <= 0) {
                    $metrics->put($fuelLog->id, $this->unavailableMetrics('No positive distance since the previous valid same-vehicle fuel log.'));

                    continue;
                }

                $efficiency = $distance / $liters;
                if ($authorizedInterval) {
                    $comparisonDistances->put($fuelLog->id, round($distance, 2));
                }
                $trend = $this->trend($efficiency, $previousValidEfficiency);

                $metrics->put($fuelLog->id, [
                    'distance_since_previous_fuel_log_km' => round($distance, 2),
                    'estimated_fuel_efficiency_km_per_liter' => round($efficiency, 2),
                    'estimated_fuel_consumption_l_per_100km' => round($liters / $distance * 100, 2),
                    'fuel_efficiency_status' => 'Available',
                    'fuel_efficiency_reason' => null,
                    'fuel_efficiency_trend' => $trend,
                    'fuel_efficiency_advisory' => $trend === 'Declining' ? self::DECLINING_ADVISORY : null,
                ]);

                $previousValidEfficiency = $efficiency;
            }
        }

        return [$metrics, $comparisonDistances];
    }

    private function trend(float $efficiency, ?float $previousEfficiency): string
    {
        if ($previousEfficiency === null) {
            return 'Insufficient Data';
        }

        return match ($efficiency <=> $previousEfficiency) {
            1 => 'Improving',
            -1 => 'Declining',
            default => 'Stable',
        };
    }

    /** @param array<string, float|int|string|null> $metrics */
    private function applyMetrics(FuelLog $fuelLog, array $metrics): void
    {
        foreach ($metrics as $attribute => $value) {
            $fuelLog->setAttribute($attribute, $value);
        }
    }

    /**
     * Known times define chronology when every record for that vehicle/day has
     * one. If any historical time is missing, creation order is the only
     * non-fabricated stable fallback for that entire day.
     *
     * @param  Collection<int, FuelLog>  $fuelLogs
     * @return Collection<int, FuelLog>
     */
    private function chronologically(Collection $fuelLogs): Collection
    {
        return $fuelLogs
            ->groupBy(fn (FuelLog $fuelLog): string => $fuelLog->date?->format('Y-m-d') ?? '')
            ->sortKeys()
            ->flatMap(function (Collection $sameDayLogs): Collection {
                $hasMissingTime = $sameDayLogs->contains(
                    fn (FuelLog $fuelLog): bool => trim((string) $fuelLog->refuel_time) === ''
                );

                if ($hasMissingTime) {
                    return $sameDayLogs->sortBy(
                        fn (FuelLog $fuelLog): string => sprintf(
                            '%s %020d',
                            $fuelLog->created_at?->format('Y-m-d H:i:s.u') ?? '',
                            $fuelLog->id
                        )
                    );
                }

                return $sameDayLogs->sortBy(
                    fn (FuelLog $fuelLog): string => sprintf(
                        '%s %020d',
                        $fuelLog->refuel_time,
                        $fuelLog->id
                    )
                );
            })
            ->values();
    }

    /** @return array<string, float|int|string|null> */
    private function unavailableMetrics(string $reason = 'Required fuel interval data is unavailable.'): array
    {
        return [
            'distance_since_previous_fuel_log_km' => null,
            'estimated_fuel_efficiency_km_per_liter' => null,
            'estimated_fuel_consumption_l_per_100km' => null,
            'fuel_efficiency_status' => 'Insufficient Data',
            'fuel_efficiency_reason' => $reason,
            'fuel_efficiency_trend' => 'Insufficient Data',
            'fuel_efficiency_advisory' => null,
        ];
    }

    /** @return array<string, float|int|string|null> */
    private function notApplicableMetrics(): array
    {
        return [
            ...$this->unavailableMetrics('Liquid-fuel efficiency is not applicable to this vehicle.'),
            'fuel_efficiency_status' => 'Not Applicable',
        ];
    }

    /** @return array{total_liters_recorded: float, total_fuel_cost: float, latest_valid_estimated_efficiency_km_per_liter: null, aggregate_estimated_efficiency_km_per_liter: null, valid_efficiency_interval_count: int, total_valid_interval_distance_km: float, liters_in_valid_intervals: float} */
    private function emptySummary(): array
    {
        return [
            'total_liters_recorded' => 0.0,
            'total_fuel_cost' => 0.0,
            'latest_valid_estimated_efficiency_km_per_liter' => null,
            'aggregate_estimated_efficiency_km_per_liter' => null,
            'valid_efficiency_interval_count' => 0,
            'total_valid_interval_distance_km' => 0.0,
            'liters_in_valid_intervals' => 0.0,
            'aggregate_estimated_consumption_l_per_100km' => null,
            'measured_full_to_full_interval_count' => 0,
            'measured_full_to_full_distance_km' => 0.0,
            'measured_full_to_full_liters' => 0.0,
            'aggregate_measured_km_per_liter' => null,
            'aggregate_measured_l_per_100km' => null,
        ];
    }
}
