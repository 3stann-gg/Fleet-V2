<?php

namespace App\Services;

use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use Carbon\CarbonImmutable;

/**
 * Evaluates one configured maintenance plan on a whichever-comes-first basis.
 *
 * Each configured basis (calendar, mileage) is evaluated separately. The plan is due when
 * either reached threshold is due, and overdue when either is past. A basis that cannot be
 * evaluated (missing anchor date, anchor odometer or current odometer) is "unconfirmed": it
 * is never treated as zero and never taken as proof that the service is not yet due.
 */
class MaintenancePlanDueCalculator
{
    public const STATE_LABELS = [
        'not_configured' => 'Not Configured',
        'unconfirmed' => 'Information Unconfirmed',
        'not_yet_due' => 'Not Yet Due',
        'upcoming' => 'Upcoming',
        'due' => 'Due',
        'overdue' => 'Overdue',
        'completed' => 'Completed',
        'retired' => 'Retired',
    ];

    private const URGENCY = ['overdue', 'due', 'upcoming', 'unconfirmed', 'not_yet_due'];

    public function __construct(
        private PreventiveMaintenanceRecurrenceCalculator $calendar,
    ) {}

    /**
     * @return array{
     *     plan_id: int,
     *     plan_type: string,
     *     plan_type_label: string,
     *     status: string,
     *     state: string,
     *     label: string,
     *     time: array{configured: bool, state: string, label: string, interval: ?string, next_date: ?string, days_remaining: ?int, reason: ?string},
     *     mileage: array{configured: bool, state: string, label: string, interval_km: ?int, next_odometer: ?float, current_odometer: ?float, km_remaining: ?float, reason: ?string},
     *     information_gaps: list<string>,
     *     basis: array{source: string, source_label: string, reference: string},
     *     anchor: array{date: ?string, odometer: ?float},
     *     vehicle_condition: ?string,
     *     condition_changed: bool,
     *     last_completed_maintenance_id: ?int
     * }
     */
    public function evaluate(VehicleMaintenancePlan $plan, Vehicle $vehicle, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::now((string) config('app.timezone')))->startOfDay();
        $time = $this->timeBasis($plan, $today);
        $mileage = $this->mileageBasis($plan, $vehicle);

        $state = match ($plan->status) {
            VehicleMaintenancePlan::STATUS_COMPLETED => 'completed',
            VehicleMaintenancePlan::STATUS_RETIRED => 'retired',
            default => $this->combinedState([$time, $mileage]),
        };

        return [
            'plan_id' => (int) $plan->getKey(),
            'plan_type' => $plan->plan_type,
            'plan_type_label' => VehicleMaintenancePlan::TYPE_LABELS[$plan->plan_type] ?? $plan->plan_type,
            'status' => $plan->status,
            'state' => $state,
            'label' => self::STATE_LABELS[$state],
            'time' => $time,
            'mileage' => $mileage,
            'information_gaps' => array_values(array_filter([
                $time['state'] === 'unconfirmed' ? $time['reason'] : null,
                $mileage['state'] === 'unconfirmed' ? $mileage['reason'] : null,
            ])),
            'basis' => [
                'source' => $plan->basis_source,
                'source_label' => VehicleMaintenancePlan::BASIS_SOURCES[$plan->basis_source] ?? $plan->basis_source,
                'reference' => $plan->basis_reference,
            ],
            'anchor' => [
                'date' => $plan->anchor_date?->toDateString(),
                'odometer' => $plan->anchor_odometer === null ? null : (float) $plan->anchor_odometer,
            ],
            'vehicle_condition' => $plan->vehicle_condition,
            'condition_changed' => $plan->vehicle_condition !== null
                && $vehicle->vehicle_condition !== null
                && $plan->vehicle_condition !== $vehicle->vehicle_condition,
            'last_completed_maintenance_id' => $plan->last_completed_maintenance_id,
        ];
    }

    /**
     * Combine basis states. A reached threshold always wins; otherwise an unconfirmed basis
     * prevents the plan from being reported as safely not yet due.
     *
     * @param  list<array{state: string}>  $bases
     */
    public function combinedState(array $bases): string
    {
        $states = collect($bases)->pluck('state')->reject(fn (string $state): bool => $state === 'not_configured');

        if ($states->isEmpty()) {
            return 'not_configured';
        }

        foreach (self::URGENCY as $state) {
            if ($states->contains($state)) {
                return $state;
            }
        }

        return 'unconfirmed';
    }

    /** @return array{configured: bool, state: string, label: string, interval: ?string, next_date: ?string, days_remaining: ?int, reason: ?string} */
    private function timeBasis(VehicleMaintenancePlan $plan, CarbonImmutable $today): array
    {
        if (! $plan->hasTimeInterval()) {
            return $this->timeResult(false, 'not_configured', null, null, null, null);
        }

        $interval = "{$plan->time_interval_value} {$plan->time_interval_unit}";

        if ($plan->anchor_date === null) {
            return $this->timeResult(true, 'unconfirmed', $interval, null, null, 'The service anchor date is not recorded, so the calendar due date cannot be calculated.');
        }

        $nextDate = $this->calendar->calculateIntervalDueDate(
            CarbonImmutable::parse($plan->anchor_date->toDateString(), (string) config('app.timezone')),
            $plan->time_interval_unit,
            $plan->time_interval_value,
            (bool) $plan->preserve_month_end,
        );
        $days = (int) round($today->diffInDays($nextDate, false));
        $upcomingDays = max(0, (int) config('fleet_health.maintenance.due_soon_days', 30));

        $state = match (true) {
            $days < 0 => 'overdue',
            $days === 0 => 'due',
            $days <= $upcomingDays => 'upcoming',
            default => 'not_yet_due',
        };

        return $this->timeResult(true, $state, $interval, $nextDate->toDateString(), $days, null);
    }

    /** @return array{configured: bool, state: string, label: string, interval_km: ?int, next_odometer: ?float, current_odometer: ?float, km_remaining: ?float, reason: ?string} */
    private function mileageBasis(VehicleMaintenancePlan $plan, Vehicle $vehicle): array
    {
        if (! $plan->hasMileageInterval()) {
            return $this->mileageResult(false, 'not_configured', null, null, null, null, null);
        }

        $interval = (int) $plan->mileage_interval_km;
        $current = $vehicle->current_odometer === null ? null : (float) $vehicle->current_odometer;

        if ($plan->anchor_odometer === null) {
            return $this->mileageResult(true, 'unconfirmed', $interval, null, $current, null, 'The service anchor odometer is not recorded, so the mileage threshold cannot be calculated.');
        }

        $nextOdometer = round((float) $plan->anchor_odometer + $interval, 2);

        if ($current === null) {
            return $this->mileageResult(true, 'unconfirmed', $interval, $nextOdometer, null, null, 'The vehicle\'s current odometer is not recorded, so mileage due status cannot be confirmed.');
        }

        if ($current < (float) $plan->anchor_odometer) {
            return $this->mileageResult(true, 'unconfirmed', $interval, $nextOdometer, $current, null, 'The current odometer is below the service anchor odometer; reconcile the odometer before relying on the mileage threshold.');
        }

        $remaining = round($nextOdometer - $current, 2);
        $upcomingKm = max(0, (int) config('fleet_health.maintenance.upcoming_km', 0));

        $state = match (true) {
            $remaining < 0 => 'overdue',
            $remaining == 0 => 'due',
            $upcomingKm > 0 && $remaining <= $upcomingKm => 'upcoming',
            default => 'not_yet_due',
        };

        return $this->mileageResult(true, $state, $interval, $nextOdometer, $current, $remaining, null);
    }

    /** @return array{configured: bool, state: string, label: string, interval: ?string, next_date: ?string, days_remaining: ?int, reason: ?string} */
    private function timeResult(bool $configured, string $state, ?string $interval, ?string $nextDate, ?int $days, ?string $reason): array
    {
        return [
            'configured' => $configured,
            'state' => $state,
            'label' => self::STATE_LABELS[$state],
            'interval' => $interval,
            'next_date' => $nextDate,
            'days_remaining' => $days,
            'reason' => $reason,
        ];
    }

    /** @return array{configured: bool, state: string, label: string, interval_km: ?int, next_odometer: ?float, current_odometer: ?float, km_remaining: ?float, reason: ?string} */
    private function mileageResult(bool $configured, string $state, ?int $interval, ?float $nextOdometer, ?float $current, ?float $remaining, ?string $reason): array
    {
        return [
            'configured' => $configured,
            'state' => $state,
            'label' => self::STATE_LABELS[$state],
            'interval_km' => $interval,
            'next_odometer' => $nextOdometer,
            'current_odometer' => $current,
            'km_remaining' => $remaining,
            'reason' => $reason,
        ];
    }
}
