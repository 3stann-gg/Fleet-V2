<?php

namespace App\Services;

use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Role-scoped dashboard analytics.
 *
 * Every section is gated by an existing permission, and every query uses the dashboard's existing
 * data scopes (driver: own records, department head: own department, maintenance: no dispatch
 * data). Sections are either "current" snapshots of present state or "period" aggregates over the
 * selected Manila calendar dates; the two are labelled and never mixed. Only aggregate counts and
 * sums are returned: no patient names, contacts, licence numbers, coordinates or registration
 * identifiers.
 */
class DashboardAnalyticsService
{
    public const PRESETS = ['7d', '30d', '90d', 'month', 'custom'];

    public const MAX_RANGE_DAYS = 366;

    /** Trip statuses that mean a dispatch is in progress. */
    public const ONGOING_DISPATCH_STATUSES = ['Assigned', 'En Route', 'Arrived'];

    public function __construct(
        private MaintenancePlanDueCalculator $planCalculator,
        private VehicleRegistrationService $registration,
        private FuelPriceAnalyticsService $fuelPrices,
        private EnergyAnalyticsService $energy,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Data scopes (mirror the scope closures in DashboardController::buildDashboardData)
    |--------------------------------------------------------------------------
    */

    /** Vehicles a user may see on the dashboard. Archived handling is left to each metric. */
    public function vehicleQuery(User $user): Builder
    {
        $query = Vehicle::query();

        if ($user->hasRole('driver')) {
            $vehicleId = $user->driverProfile?->assigned_vehicle_id;
            $vehicleId ? $query->where('id', $vehicleId) : $query->whereRaw('1 = 0');
        } elseif ($user->hasRole('department_head')) {
            $user->department ? $query->where('department', $user->department) : $query->whereRaw('1 = 0');
        }

        return $query;
    }

    public function dispatchQuery(User $user): Builder
    {
        $query = Dispatch::query();

        if ($user->hasRole('driver')) {
            $driverId = $user->driverProfile?->id;
            $driverId
                ? $query->whereHas('reservation', fn (Builder $reservation) => $reservation->where('driver_id', $driverId))
                : $query->whereRaw('1 = 0');
        } elseif ($user->hasRole('department_head')) {
            $user->department
                ? $query->whereHas('reservation', fn (Builder $reservation) => $reservation->where('department', $user->department))
                : $query->whereRaw('1 = 0');
        } elseif ($user->hasRole('maintenance')) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    public function reservationQuery(User $user): Builder
    {
        $query = Reservation::query()->whereNull('archived_at');

        if ($user->hasRole('driver')) {
            $driverId = $user->driverProfile?->id;
            $driverId ? $query->where('driver_id', $driverId) : $query->whereRaw('1 = 0');
        } elseif ($user->hasRole('department_head')) {
            $user->department ? $query->where('department', $user->department) : $query->whereRaw('1 = 0');
        } elseif ($user->hasRole('maintenance')) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * Drivers per vehicle. Numerator: non-archived drivers whose status is Available or On Duty.
     * Denominator: non-archived vehicles whose status is Available, On Trip or Maintenance. Null
     * when there is no vehicle. A ratio does not show that qualified drivers exist for every
     * vehicle type or shift.
     *
     * @return array{activeDrivers: int, activeVehicles: int, driversPerVehicle: ?float}
     */
    public function driverVehicleRatio(): array
    {
        $activeDrivers = Driver::query()->whereNull('archived_at')->whereIn('status', ['Available', 'On Duty'])->count();
        $activeVehicles = Vehicle::query()->whereNull('archived_at')->whereIn('status', ['Available', 'On Trip', 'Maintenance'])->count();

        return [
            'activeDrivers' => $activeDrivers,
            'activeVehicles' => $activeVehicles,
            'driversPerVehicle' => $activeVehicles > 0 ? round($activeDrivers / $activeVehicles, 2) : null,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Visibility
    |--------------------------------------------------------------------------
    */

    /**
     * Which analytics sections a user may receive, derived only from existing permissions and the
     * dashboard's existing role rules. No permission is created or widened.
     *
     * @return array{fleet: bool, drivers: bool, operations: bool, maintenance: bool, compliance: bool, fuel: bool}
     */
    public function visibility(User $user): array
    {
        /* Fleet-wide vehicle aggregates need vehicle module access; a driver's view is one vehicle. */
        $fleetWide = $user->canViewModule('vehicles') && ! $user->hasRole('driver');

        return [
            'fleet' => $fleetWide,
            /* Same roles as the existing driver-pool and driver-to-vehicle ratio cards. */
            'drivers' => $user->hasRole('fleet_manager', 'dispatcher', 'it_admin') && $user->canViewModule('drivers'),
            'operations' => $user->canViewModule('reservations') && $user->canViewModule('dispatch'),
            'maintenance' => $user->canViewModule('maintenance'),
            'compliance' => $fleetWide,
            /* Financial figures follow Cost Analysis access (the CostBudget viewAny gate). */
            'fuel' => $user->hasPermission('cost_analysis.view'),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Period
    |--------------------------------------------------------------------------
    */

    /**
     * Resolve a validated period selection into inclusive Manila calendar dates.
     *
     * @param  array{preset?: ?string, start_date?: ?string, end_date?: ?string}  $input
     * @return array{preset: string, start_date: string, end_date: string, days: int, granularity: string, timezone: string}
     */
    public function period(array $input, ?CarbonImmutable $now = null): array
    {
        $timezone = (string) config('app.timezone');
        $today = ($now ?? CarbonImmutable::now($timezone))->setTimezone($timezone)->startOfDay();
        $preset = $input['preset'] ?? '30d';

        [$start, $end] = match ($preset) {
            '7d' => [$today->subDays(6), $today],
            '90d' => [$today->subDays(89), $today],
            'month' => [$today->startOfMonth(), $today],
            'custom' => [
                CarbonImmutable::createFromFormat('!Y-m-d', (string) $input['start_date'], $timezone),
                CarbonImmutable::createFromFormat('!Y-m-d', (string) $input['end_date'], $timezone),
            ],
            default => [$today->subDays(29), $today],
        };
        $days = (int) round($start->diffInDays($end)) + 1;

        return [
            'preset' => $preset,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'days' => $days,
            'granularity' => match (true) {
                $days <= 31 => 'day',
                $days <= 120 => 'week',
                default => 'month',
            },
            'timezone' => $timezone,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Analytics
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array{preset: string, start_date: string, end_date: string, days: int, granularity: string, timezone: string}  $period
     * @return array<string, mixed>
     */
    public function build(User $user, array $period, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now((string) config('app.timezone'));
        $visible = $this->visibility($user);
        $sections = [];

        if ($visible['fleet']) {
            $sections['fleet'] = $this->fleet($user);
        }

        if ($visible['drivers']) {
            $sections['drivers'] = $this->drivers();
        }

        if ($visible['operations']) {
            $sections['operations'] = $this->operations($user, $period);
        }

        if ($visible['maintenance']) {
            $sections['maintenance'] = $this->maintenance($user, $period, $now);
        }

        if ($visible['compliance']) {
            $sections['compliance'] = $this->compliance($user);
        }

        if ($visible['fuel']) {
            $sections['fuel'] = $this->fuel($period);
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'period' => $period,
            'visible_sections' => array_keys($sections),
            'sections' => $sections,
            'links' => $this->links($user),
        ];
    }

    /** @return array<string, mixed> */
    private function fleet(User $user): array
    {
        $base = fn (): Builder => $this->vehicleQuery($user)->whereNull('archived_at');

        return [
            'kind' => 'current',
            'label' => 'Current vehicle status (not affected by the selected period)',
            'total' => $base()->count(),
            'ready' => $base()->where('status', 'Available')
                ->where(fn (Builder $query) => $query->where('readiness_status', 'ready')->orWhereNull('readiness_status'))
                ->count(),
            'by_status' => $this->distribution($base(), 'status', ['Available', 'On Trip', 'Maintenance', 'Out of Service']),
            'by_type' => $this->distribution($base(), 'vehicle_type', Vehicle::TYPE_OPTIONS),
            'by_powertrain' => collect($this->distribution($base(), 'powertrain_type', array_keys(Vehicle::POWERTRAIN_LABELS)))
                ->map(fn (array $row): array => [...$row, 'label' => $row['key'] === null ? 'Not recorded' : (Vehicle::POWERTRAIN_LABELS[$row['key']] ?? $row['key'])])
                ->all(),
            'basis' => 'Non-archived vehicles, each counted once by its current status. Statuses are mutually exclusive.',
        ];
    }

    /** @return array<string, mixed> */
    private function drivers(): array
    {
        $base = fn (): Builder => Driver::query()->whereNull('archived_at');
        $assigned = Reservation::query()
            ->whereNotNull('driver_id')
            ->whereHas('dispatch', fn (Builder $dispatch) => $dispatch->whereNull('archived_at')->whereIn('trip_status', self::ONGOING_DISPATCH_STATUSES))
            ->distinct()
            ->count('driver_id');
        $ratio = $this->driverVehicleRatio();

        return [
            'kind' => 'current',
            'label' => 'Current driver availability (not affected by the selected period)',
            'total' => $base()->count(),
            'by_status' => $this->distribution($base(), 'status', ['Available', 'On Duty', 'On Leave', 'Inactive']),
            'active' => $ratio['activeDrivers'],
            'assigned_to_ongoing_dispatch' => $assigned,
            'ratio' => [
                'value' => $ratio['driversPerVehicle'],
                'numerator' => $ratio['activeDrivers'],
                'denominator' => $ratio['activeVehicles'],
                'definition' => 'Active drivers (Available or On Duty) per active vehicle (Available, On Trip or Maintenance); archived records excluded.',
                'limitation' => 'A ratio does not show that qualified drivers are available for every vehicle type or shift.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    private function operations(User $user, array $period): array
    {
        [$from, $until] = $this->bounds($period);
        $untilDate = $until->toDateString();
        $reservationsCreated = fn (): Builder => $this->reservationQuery($user)
            ->where('created_at', '>=', $from->format('Y-m-d H:i:s'))->where('created_at', '<', $until->format('Y-m-d H:i:s'));
        $dispatchesDated = fn (): Builder => $this->dispatchQuery($user)->whereNull('archived_at')
            ->where('dispatch_date', '>=', $period['start_date'])->where('dispatch_date', '<', $untilDate);
        $completedWithoutTimestamp = $dispatchesDated()->where('trip_status', 'Completed')->whereNull('completed_at')->count();

        return [
            'kind' => 'period',
            'current' => [
                'kind' => 'current',
                'pending_reservations' => $this->reservationQuery($user)->where('status', 'Pending')->count(),
                'open_emergency_requests' => $this->reservationQuery($user)->whereIn('priority', ['emergency', 'Emergency'])
                    ->whereIn('status', ['Pending', 'Approved', 'Scheduled'])->count(),
                'ongoing_dispatches' => $this->dispatchQuery($user)->whereNull('archived_at')
                    ->whereIn('trip_status', self::ONGOING_DISPATCH_STATUSES)->count(),
            ],
            'reservations_created' => [
                'label' => 'Reservations created in the period, by current status',
                'date_field' => 'created_at',
                'total' => $reservationsCreated()->count(),
                'by_status' => $this->distribution($reservationsCreated(), 'status', ['Pending', 'Approved', 'Scheduled', 'Completed', 'Rejected', 'Cancelled']),
                'by_request_type' => collect($this->distribution($reservationsCreated(), 'request_type', []))
                    ->map(fn (array $row): array => [...$row, 'label' => $this->requestTypeLabel($row['key'])])
                    ->sortByDesc('count')
                    ->values()
                    ->all(),
                'trend' => $this->trend($reservationsCreated(), 'created_at', $period),
            ],
            'reservations_scheduled' => [
                'label' => 'Reservations scheduled for a date in the period',
                'date_field' => 'schedule_date',
                'total' => $this->reservationQuery($user)
                    ->where('schedule_date', '>=', $period['start_date'])->where('schedule_date', '<', $untilDate)
                    ->count(),
            ],
            'dispatches' => [
                'label' => 'Dispatches dated in the period, by current trip status',
                'date_field' => 'dispatch_date',
                'total' => $dispatchesDated()->count(),
                'by_status' => $this->distribution($dispatchesDated(), 'trip_status', Dispatch::STATUSES),
                'trend' => $this->trend($dispatchesDated(), 'dispatch_date', $period),
            ],
            'trips_completed' => [
                'label' => 'Trips completed in the period (recorded completion time)',
                'date_field' => 'completed_at',
                'total' => $this->dispatchQuery($user)->whereNull('archived_at')
                    ->where('trip_status', 'Completed')
                    ->where('completed_at', '>=', $from->format('Y-m-d H:i:s'))->where('completed_at', '<', $until->format('Y-m-d H:i:s'))
                    ->count(),
                'completed_without_timestamp' => $completedWithoutTimestamp,
                'coverage_note' => $completedWithoutTimestamp > 0
                    ? $completedWithoutTimestamp.' completed dispatch(es) dated in this period have no recorded completion time and are not counted here.'
                    : null,
            ],
            'basis' => 'Archived reservations and dispatches are excluded. Each record is counted once; related dispatches and reassignments do not duplicate reservations.',
        ];
    }

    /**
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    private function maintenance(User $user, array $period, CarbonImmutable $now): array
    {
        [, $until] = $this->bounds($period);
        $vehicleIds = fn () => $this->vehicleQuery($user)->whereNull('archived_at')->select('id');
        $plans = VehicleMaintenancePlan::query()
            ->where('status', VehicleMaintenancePlan::STATUS_ACTIVE)
            ->whereIn('vehicle_id', $vehicleIds())
            ->with('vehicle')
            ->get();
        $today = $now->setTimezone((string) config('app.timezone'))->startOfDay();
        $evaluations = $plans->map(fn (VehicleMaintenancePlan $plan): array => [
            'vehicle_id' => (int) $plan->vehicle_id,
            'state' => $this->planCalculator->evaluate($plan, $plan->vehicle, $today)['state'],
        ]);
        $vehicleStates = $evaluations->groupBy('vehicle_id')
            ->map(fn (Collection $rows): string => $this->planCalculator->combinedState(
                $rows->map(fn (array $row): array => ['state' => $row['state']])->values()->all()
            ));
        $stateOrder = ['overdue', 'due', 'upcoming', 'unconfirmed', 'not_yet_due'];
        $count = fn (Collection $states): array => collect($stateOrder)
            ->map(fn (string $state): array => [
                'key' => $state,
                'label' => MaintenancePlanDueCalculator::STATE_LABELS[$state],
                'count' => $states->filter(fn (string $value): bool => $value === $state)->count(),
            ])
            ->all();
        $vehicles = fn (): Builder => $this->vehicleQuery($user)->whereNull('archived_at');

        return [
            'kind' => 'current',
            'label' => 'Current maintenance planning state (time and mileage, whichever comes first)',
            'plans_by_state' => $count($evaluations->pluck('state')),
            'vehicles_by_state' => $count($vehicleStates->values()),
            'active_plan_count' => $plans->count(),
            'vehicles_with_active_plans' => $vehicleStates->count(),
            'vehicles_without_active_plan' => $vehicles()
                ->whereDoesntHave('maintenancePlans', fn (Builder $plan) => $plan->where('status', VehicleMaintenancePlan::STATUS_ACTIVE))
                ->count(),
            'brand_new_without_first_service_plan' => $vehicles()->where('vehicle_condition', 'brand_new')
                ->whereDoesntHave('maintenancePlans', fn (Builder $plan) => $plan->where('plan_type', VehicleMaintenancePlan::TYPE_FIRST_SERVICE))
                ->count(),
            'second_hand_history_not_recorded' => $vehicles()->where('vehicle_condition', 'second_hand')
                ->whereNull('maintenance_history_status')
                ->count(),
            'second_hand_intake_recommended' => $vehicles()->where('vehicle_condition', 'second_hand')
                ->where(fn (Builder $query) => $query->whereNull('maintenance_history_status')->orWhere('maintenance_history_status', '!=', 'verified'))
                ->whereDoesntHave('maintenances', fn (Builder $maintenance) => $maintenance
                    ->where('status', 'Completed')
                    ->where('maintenance_type', 'Inspection')
                    ->whereNull('archived_at')
                    ->where(fn (Builder $date) => $date
                        ->whereNull('vehicles.acquisition_date')
                        ->orWhereRaw('DATE(maintenances.completion_date) >= DATE(vehicles.acquisition_date)')))
                ->count(),
            'vehicles_in_maintenance' => $vehicles()->where('status', 'Maintenance')->count(),
            'open_work_orders' => Maintenance::query()->whereNull('archived_at')->whereIn('vehicle_id', $vehicleIds())
                ->whereIn('status', ['Scheduled', 'In Progress'])
                ->count(),
            'work_orders_completed_in_period' => [
                'kind' => 'period',
                'date_field' => 'completion_date',
                'count' => Maintenance::query()->whereNull('archived_at')->whereIn('vehicle_id', $vehicleIds())
                    ->where('status', 'Completed')
                    ->where('completion_date', '>=', $period['start_date'])->where('completion_date', '<', $until->toDateString())
                    ->count(),
            ],
            'basis' => 'Plan states come from the maintenance plan due calculator. An unknown or unconfirmed odometer is never treated as zero; such plans show as Information Unconfirmed. Advisories do not restrict dispatch.',
        ];
    }

    /** @return array<string, mixed> */
    private function compliance(User $user): array
    {
        $assessments = $this->vehicleQuery($user)->whereNull('archived_at')
            ->get([
                'id', 'vehicle_condition', 'powertrain_type', 'plate_number', 'conduction_sticker_number',
                'registration_expiry', 'registration_record_status', 'registration_reviewed_at', 'insurance_expiry',
                'insurance_policy_number', 'ownership_transfer_status', 'ownership_transfer_completed_at',
                'mv_file_number', 'certificate_of_registration_number', 'official_receipt_number', 'chassis_number', 'engine_number',
            ])
            ->map(fn (Vehicle $vehicle): array => $this->registration->assess($vehicle));
        $states = fn (string $key, array $order): array => collect($order)
            ->map(fn (string $state): array => [
                'key' => $state,
                'label' => VehicleRegistrationService::STATE_LABELS[$state],
                'count' => $assessments->filter(fn (array $assessment): bool => $assessment[$key]['state'] === $state)->count(),
            ])
            ->all();
        $transferApplicable = $assessments->filter(fn (array $assessment): bool => $assessment['ownership_transfer']['applicable']);

        return [
            'kind' => 'current',
            'label' => 'Current registration, insurance and ownership-transfer records',
            'vehicle_count' => $assessments->count(),
            'registration' => $states('registration', ['valid', 'expiring_soon', 'expired', 'pending_documentation', 'not_recorded']),
            'insurance' => $states('insurance', ['valid', 'expiring_soon', 'expired', 'not_recorded']),
            'ownership_transfer' => [
                'applicable_vehicles' => $transferApplicable->count(),
                'by_state' => $transferApplicable
                    ->countBy(fn (array $assessment): string => $assessment['ownership_transfer']['label'])
                    ->map(fn (int $count, string $label): array => ['label' => $label, 'count' => $count])
                    ->sortBy('label')
                    ->values()
                    ->all(),
            ],
            'basis' => 'Assessed from internally recorded Fleet dates and references with the configured reminder thresholds. Not verified with the LTO or the insurer; a missing record is never counted as valid.',
        ];
    }

    /**
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    private function fuel(array $period): array
    {
        $filters = ['start_date' => $period['start_date'], 'end_date' => $period['end_date']];
        $prices = $this->fuelPrices->analyze($filters);
        $energy = $this->energy->analyze($filters);
        $types = collect($prices['fuel_types'])->map(fn (array $type): array => [
            'fuel_type' => $type['fuel_type'],
            'record_count' => $type['record_count'],
            'total_liters' => $type['total_liters'],
            'total_expenditure' => $type['total_expenditure'],
            'latest_price' => $type['latest_price'],
            'volume_weighted_average_price' => $type['volume_weighted_average_price'],
            'price_change' => $type['price_change'],
            'price_change_percent' => $type['price_change_percent'],
            'monthly' => $type['monthly'],
        ]);
        $litersCentis = (int) $types->sum(fn (array $type): int => (int) round((float) $type['total_liters'] * 100));
        $costCents = (int) $types->sum(fn (array $type): int => (int) round((float) $type['total_expenditure'] * 100));

        return [
            'kind' => 'period',
            'label' => 'Recorded fuel and charging transactions in the period (actual, not projected)',
            'source' => FuelPriceAnalyticsService::SOURCE_NOTE,
            'fuel_types' => $types->values()->all(),
            'fuel' => [
                'total_liters' => $litersCentis / 100,
                'total_expenditure' => $costCents / 100,
                'record_count' => (int) $types->sum('record_count'),
            ],
            'charging' => [
                'total_kwh' => $energy['summary']['electricity_kwh'],
                'total_cost' => $energy['summary']['charging_cost'],
            ],
            'efficiency' => [
                'estimated_km_per_liter' => $energy['summary']['estimated_fuel_efficiency_km_per_liter'],
                'estimated_interval_count' => $energy['summary']['valid_fuel_efficiency_interval_count'],
                'measured_km_per_liter' => $energy['summary']['measured_fuel_efficiency_km_per_liter'] ?? null,
                'measured_interval_count' => $energy['summary']['measured_full_to_full_interval_count'] ?? 0,
                'note' => 'Estimated efficiency assumes each fill tops up the tank. Measured efficiency uses only consecutive full-tank fills.',
            ],
            'units_note' => 'Litres and kWh are reported separately and never added together; only peso amounts may be combined.',
            'projection_note' => 'Fuel cost scenarios are in Cost Analysis. The dashboard shows recorded transactions only.',
        ];
    }

    /** @return array<string, ?string> */
    private function links(User $user): array
    {
        return [
            'vehicles' => $user->canViewModule('vehicles') ? route('fleet') : null,
            'reservations' => $user->canViewModule('reservations') ? route('reservation.index') : null,
            'dispatch' => $user->canViewModule('dispatch') ? route('dispatch') : null,
            'maintenance' => $user->canViewModule('maintenance') ? route('maintenance') : null,
            'fuel' => $user->canViewModule('fuel') ? route('fuel') : null,
            'cost_analysis' => $user->hasPermission('cost_analysis.view') ? route('cost-analysis') : null,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Inclusive start and exclusive end of the period in the application timezone (Asia/Manila),
     * which is the timezone timestamps are stored in.
     *
     * @param  array<string, mixed>  $period
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function bounds(array $period): array
    {
        $timezone = (string) config('app.timezone');

        return [
            CarbonImmutable::createFromFormat('!Y-m-d', $period['start_date'], $timezone),
            CarbonImmutable::createFromFormat('!Y-m-d', $period['end_date'], $timezone)->addDay(),
        ];
    }

    /**
     * Counts per value of one column: known values first in a fixed order (zeros included), then
     * any other recorded values. Null or blank values are reported once as "Not recorded".
     *
     * @param  list<string>  $knownValues
     * @return list<array{key: ?string, label: string, count: int}>
     */
    private function distribution(Builder $query, string $column, array $knownValues): array
    {
        $counts = $query->toBase()
            ->reorder()
            ->selectRaw("{$column} as bucket_value, COUNT(*) as aggregate")
            ->groupBy($column)
            ->get()
            ->map(fn (object $row): array => ['value' => $row->bucket_value, 'count' => (int) $row->aggregate]);
        $rows = collect($knownValues)->map(fn (string $value): array => [
            'key' => $value,
            'label' => $value,
            'count' => (int) $counts->where('value', $value)->sum('count'),
        ]);
        $unrecorded = 0;

        foreach ($counts as $row) {
            if ($row['value'] === null || trim((string) $row['value']) === '') {
                $unrecorded += $row['count'];
            } elseif (! in_array($row['value'], $knownValues, true)) {
                $rows->push(['key' => (string) $row['value'], 'label' => (string) $row['value'], 'count' => $row['count']]);
            }
        }

        if ($unrecorded > 0) {
            $rows->push(['key' => null, 'label' => 'Not recorded', 'count' => $unrecorded]);
        }

        return $rows->values()->all();
    }

    /**
     * Records per day, ISO week (Monday start, clipped to the period) or month, for every bucket of
     * the period in chronological order. A bucket with no records is a recorded zero.
     *
     * @param  array<string, mixed>  $period
     * @return list<array{bucket: string, start_date: string, end_date: string, label: string, count: int}>
     */
    private function trend(Builder $query, string $column, array $period): array
    {
        $daily = $query->toBase()
            ->reorder()
            ->selectRaw("DATE({$column}) as bucket_day, COUNT(*) as aggregate")
            ->groupByRaw("DATE({$column})")
            ->pluck('aggregate', 'bucket_day');
        $timezone = (string) config('app.timezone');
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $period['start_date'], $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $period['end_date'], $timezone);
        $buckets = [];

        for ($cursor = $start; $cursor->lessThanOrEqualTo($end); $cursor = $cursor->addDay()) {
            $weekStart = $cursor->startOfWeek(CarbonImmutable::MONDAY);
            [$key, $label] = match ($period['granularity']) {
                'week' => [$weekStart->toDateString(), 'Week of '.$weekStart->format('M j')],
                'month' => [$cursor->format('Y-m'), $cursor->format('M Y')],
                default => [$cursor->toDateString(), $cursor->format('M j')],
            };
            $buckets[$key] ??= ['bucket' => $key, 'start_date' => $cursor->toDateString(), 'end_date' => $cursor->toDateString(), 'label' => $label, 'count' => 0];
            $buckets[$key]['end_date'] = $cursor->toDateString();
            $buckets[$key]['count'] += (int) ($daily[$cursor->toDateString()] ?? 0);
        }

        return array_values($buckets);
    }

    private function requestTypeLabel(?string $type): string
    {
        return match (true) {
            $type === null => 'Not recorded',
            $type === Reservation::SUPPLIER_PICKUP => 'Supplier Pickup',
            default => Reservation::REQUEST_TYPE_LABELS[$type] ?? Reservation::LEGACY_REQUEST_TYPE_LABELS[$type] ?? $type,
        };
    }
}
