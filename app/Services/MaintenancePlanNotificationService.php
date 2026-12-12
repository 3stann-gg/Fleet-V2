<?php

namespace App\Services;

use App\Models\User;
use App\Models\VehicleMaintenancePlan;
use Carbon\CarbonImmutable;

/**
 * Creates reminders for active maintenance plans whose calendar or mileage threshold is
 * upcoming, due or overdue. Each reminder is keyed by plan, basis and threshold, so repeated
 * or concurrent runs reuse one notification per user instead of creating duplicates. A new
 * threshold (after a completion advances the plan) produces a new key.
 */
class MaintenancePlanNotificationService
{
    public const EVENT_PREFIX = 'maintenance_plan_due';

    public function __construct(
        private MaintenancePlanDueCalculator $calculator,
    ) {}

    public function notify(User $user, int $warningDays): void
    {
        if (! $user->canViewModule('maintenance')) {
            return;
        }

        $today = CarbonImmutable::now((string) config('app.timezone'))->startOfDay();

        VehicleMaintenancePlan::query()
            ->where('status', VehicleMaintenancePlan::STATUS_ACTIVE)
            ->whereHas('vehicle', fn ($query) => $query->whereNull('archived_at'))
            ->with('vehicle')
            ->orderBy('id')
            ->each(function (VehicleMaintenancePlan $plan) use ($user, $warningDays, $today): void {
                $evaluation = $this->calculator->evaluate($plan, $plan->vehicle, $today);
                $vehicleName = trim(($plan->vehicle->brand ?? '').' '.($plan->vehicle->model ?? '')) ?: 'Vehicle';
                $planLabel = strtolower($evaluation['plan_type_label']);

                $time = $evaluation['time'];
                if (
                    in_array($time['state'], ['upcoming', 'due', 'overdue'], true)
                    && $time['days_remaining'] !== null
                    && $time['days_remaining'] <= $warningDays
                ) {
                    $this->send($user, $plan, 'time', (string) $time['next_date'], $time['state'], $time['state'] === 'overdue'
                        ? "{$vehicleName} {$planLabel} is overdue by ".abs($time['days_remaining']).' day'.(abs($time['days_remaining']) === 1 ? '' : 's').' (calendar threshold '.$time['next_date'].').'
                        : "{$vehicleName} {$planLabel} is due ".($time['days_remaining'] === 0 ? 'today' : "in {$time['days_remaining']} day".($time['days_remaining'] === 1 ? '' : 's')).' (calendar threshold '.$time['next_date'].').');
                }

                $mileage = $evaluation['mileage'];
                if (in_array($mileage['state'], ['upcoming', 'due', 'overdue'], true)) {
                    $threshold = number_format((float) $mileage['next_odometer'], 0, '.', '');
                    $remaining = (float) $mileage['km_remaining'];
                    $this->send($user, $plan, 'mileage', $threshold, $mileage['state'], $mileage['state'] === 'overdue'
                        ? "{$vehicleName} {$planLabel} is overdue by ".number_format(abs($remaining), 0)." km (mileage threshold {$threshold} km)."
                        : "{$vehicleName} {$planLabel} is due ".($remaining == 0 ? 'now' : 'within '.number_format($remaining, 0).' km')." (mileage threshold {$threshold} km).");
                }
            });
    }

    private function send(User $user, VehicleMaintenancePlan $plan, string $basis, string $threshold, string $state, string $message): void
    {
        FleetNotificationService::createUniqueWhenEnabled(
            'maintenanceDue',
            $state === 'overdue' ? 'Maintenance Overdue' : 'Maintenance Due Soon',
            $message,
            self::EVENT_PREFIX.":{$plan->id}:{$basis}:{$threshold}",
            true,
            route('maintenance'),
            $user,
        );
    }
}
