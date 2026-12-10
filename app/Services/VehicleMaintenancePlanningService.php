<?php

namespace App\Services;

use App\Models\Maintenance;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Acquisition-aware preventive maintenance planning.
 *
 * Brand-new vehicles use an explicitly configured first-service plan anchored on the recorded
 * acquisition date and acquisition odometer. Second-hand vehicles record an intake assessment
 * (history availability, last verified service, known issues); when history is not verified an
 * intake inspection is recommended as an advisory only. Intervals always come from a recorded
 * basis supplied by authorized personnel: nothing here invents a universal default interval.
 */
class VehicleMaintenancePlanningService
{
    public const AUDIT_MODULE = 'Maintenance Management';

    public function __construct(
        private MaintenancePlanDueCalculator $calculator,
    ) {}

    /**
     * @return array{
     *     vehicle_id: int,
     *     condition: ?string,
     *     condition_label: string,
     *     acquisition: array{date: ?string, odometer: ?float},
     *     current_odometer: ?float,
     *     intake: array{history_status: ?string, history_status_label: string, last_verified_service_date: ?string, last_verified_service_odometer: ?float, known_issues: ?string, inspection_after_acquisition: bool, intake_inspection_recommended: bool},
     *     state: string,
     *     label: string,
     *     plans: list<array<string, mixed>>,
     *     history: list<array<string, mixed>>,
     *     advisories: list<array{code: string, message: string}>
     * }
     */
    public function summarize(Vehicle $vehicle, ?CarbonImmutable $today = null): array
    {
        $plans = $vehicle->maintenancePlans()->orderBy('id')->get();
        $active = $plans->where('status', VehicleMaintenancePlan::STATUS_ACTIVE)->values();
        $evaluations = $active->map(fn (VehicleMaintenancePlan $plan): array => $this->calculator->evaluate($plan, $vehicle, $today))->all();
        $history = $plans->where('status', '!=', VehicleMaintenancePlan::STATUS_ACTIVE)
            ->map(fn (VehicleMaintenancePlan $plan): array => $this->calculator->evaluate($plan, $vehicle, $today))
            ->values()
            ->all();
        $state = $evaluations === []
            ? 'not_configured'
            : $this->calculator->combinedState(array_map(fn (array $evaluation): array => ['state' => $evaluation['state']], $evaluations));

        $inspectionAfterAcquisition = $this->hasCompletedInspectionSinceAcquisition($vehicle);
        $intakeRecommended = $vehicle->vehicle_condition === 'second_hand'
            && $vehicle->maintenance_history_status !== 'verified'
            && ! $inspectionAfterAcquisition;

        return [
            'vehicle_id' => (int) $vehicle->getKey(),
            'condition' => $vehicle->vehicle_condition,
            'condition_label' => Vehicle::CONDITION_LABELS[$vehicle->vehicle_condition] ?? 'Not recorded',
            'acquisition' => [
                'date' => $vehicle->acquisition_date?->toDateString(),
                'odometer' => $vehicle->acquisition_odometer === null ? null : (float) $vehicle->acquisition_odometer,
            ],
            'current_odometer' => $vehicle->current_odometer === null ? null : (float) $vehicle->current_odometer,
            'intake' => [
                'history_status' => $vehicle->maintenance_history_status,
                'history_status_label' => Vehicle::MAINTENANCE_HISTORY_STATUSES[$vehicle->maintenance_history_status] ?? 'Not recorded',
                'last_verified_service_date' => $vehicle->last_verified_service_date?->toDateString(),
                'last_verified_service_odometer' => $vehicle->last_verified_service_odometer === null ? null : (float) $vehicle->last_verified_service_odometer,
                'known_issues' => $vehicle->known_maintenance_issues,
                'inspection_after_acquisition' => $inspectionAfterAcquisition,
                'intake_inspection_recommended' => $intakeRecommended,
            ],
            'state' => $state,
            'label' => MaintenancePlanDueCalculator::STATE_LABELS[$state],
            'plans' => $evaluations,
            'history' => $history,
            'advisories' => $this->advisories($vehicle, $plans, $intakeRecommended),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function createPlan(Vehicle $vehicle, array $input, User $user): VehicleMaintenancePlan
    {
        return DB::transaction(function () use ($vehicle, $input, $user): VehicleMaintenancePlan {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->getKey());

            if ($vehicle->archived_at) {
                throw ValidationException::withMessages(['vehicle_id' => 'Archived vehicles cannot receive maintenance plans.']);
            }

            $validated = $this->validatePlan($vehicle, $input, null);
            $type = $validated['plan_type'];

            if ($type === VehicleMaintenancePlan::TYPE_FIRST_SERVICE) {
                if ($vehicle->vehicle_condition !== 'brand_new') {
                    throw ValidationException::withMessages(['plan_type' => 'A first-service plan applies only to vehicles recorded as brand-new.']);
                }

                if ($vehicle->maintenancePlans()->where('plan_type', $type)->whereIn('status', [VehicleMaintenancePlan::STATUS_ACTIVE, VehicleMaintenancePlan::STATUS_COMPLETED])->exists()) {
                    throw ValidationException::withMessages(['plan_type' => 'This vehicle already has a first-service plan.']);
                }

                $validated['anchor_date'] = $vehicle->acquisition_date?->toDateString();
                $validated['anchor_odometer'] = $vehicle->acquisition_odometer;
            } elseif ($vehicle->maintenancePlans()->where('plan_type', $type)->where('status', VehicleMaintenancePlan::STATUS_ACTIVE)->exists()) {
                throw ValidationException::withMessages(['plan_type' => 'This vehicle already has an active periodic plan. Update or retire it instead.']);
            }

            $plan = VehicleMaintenancePlan::create([
                ...$validated,
                'vehicle_id' => $vehicle->getKey(),
                'status' => VehicleMaintenancePlan::STATUS_ACTIVE,
                'vehicle_condition' => $vehicle->vehicle_condition,
                'created_by' => $user->getKey(),
                'updated_by' => $user->getKey(),
            ]);

            AuditLogService::log(
                module: self::AUDIT_MODULE,
                action: 'Maintenance Plan Created',
                description: 'Configured '.VehicleMaintenancePlan::TYPE_LABELS[$type]." plan #{$plan->id} for vehicle #{$vehicle->id}.",
                record: $plan,
                newValues: $this->auditValues($plan),
            );

            return $plan;
        });
    }

    /**
     * Change intervals, basis or anchor of an active plan. An anchor change is a reschedule and
     * requires a reason; every change is audited with old and new values.
     *
     * @param  array<string, mixed>  $input
     */
    public function updatePlan(VehicleMaintenancePlan $plan, array $input, User $user): VehicleMaintenancePlan
    {
        return DB::transaction(function () use ($plan, $input, $user): VehicleMaintenancePlan {
            $plan = VehicleMaintenancePlan::query()->lockForUpdate()->findOrFail($plan->getKey());
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($plan->vehicle_id);

            if ($plan->status !== VehicleMaintenancePlan::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['status' => 'Only active maintenance plans can be changed.']);
            }

            $validated = $this->validatePlan($vehicle, [...$input, 'plan_type' => $plan->plan_type], $plan);
            $reason = $this->requireReason($input);
            $old = $this->auditValues($plan);

            if ($plan->plan_type === VehicleMaintenancePlan::TYPE_FIRST_SERVICE) {
                unset($validated['anchor_date'], $validated['anchor_odometer']);
            }

            unset($validated['plan_type']);
            $plan->fill([...$validated, 'updated_by' => $user->getKey()]);

            if (! $plan->isDirty()) {
                return $plan;
            }

            $anchorChanged = $plan->isDirty(['anchor_date', 'anchor_odometer']);
            $plan->save();

            AuditLogService::log(
                module: self::AUDIT_MODULE,
                action: $anchorChanged ? 'Maintenance Plan Rescheduled' : 'Maintenance Plan Interval Changed',
                description: "Updated maintenance plan #{$plan->id} for vehicle #{$vehicle->id}. Reason: {$reason}",
                record: $plan,
                oldValues: $old,
                newValues: $this->auditValues($plan->refresh()),
            );

            return $plan;
        });
    }

    public function retirePlan(VehicleMaintenancePlan $plan, string $reason, User $user): VehicleMaintenancePlan
    {
        return DB::transaction(function () use ($plan, $reason, $user): VehicleMaintenancePlan {
            $plan = VehicleMaintenancePlan::query()->lockForUpdate()->findOrFail($plan->getKey());
            $reason = $this->requireReason(['change_reason' => $reason]);

            if ($plan->status !== VehicleMaintenancePlan::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['status' => 'Only active maintenance plans can be retired.']);
            }

            if ($plan->maintenances()->whereIn('status', ['Scheduled', 'In Progress'])->whereNull('archived_at')->exists()) {
                throw ValidationException::withMessages(['status' => 'Complete or cancel the open work order linked to this plan before retiring it.']);
            }

            $old = $this->auditValues($plan);
            $plan->update(['status' => VehicleMaintenancePlan::STATUS_RETIRED, 'updated_by' => $user->getKey()]);

            AuditLogService::log(
                module: self::AUDIT_MODULE,
                action: 'Maintenance Plan Retired',
                description: "Retired maintenance plan #{$plan->id}. Reason: {$reason}",
                record: $plan,
                oldValues: $old,
                newValues: $this->auditValues($plan),
            );

            return $plan;
        });
    }

    /**
     * Record acquisition odometer and, for second-hand vehicles, the intake assessment.
     * Overwriting a value that was already recorded requires a reason and is audited.
     *
     * @param  array<string, mixed>  $input
     */
    public function recordIntake(Vehicle $vehicle, array $input, User $user): Vehicle
    {
        return DB::transaction(function () use ($vehicle, $input, $user): Vehicle {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->getKey());

            if ($vehicle->archived_at) {
                throw ValidationException::withMessages(['vehicle_id' => 'Archived vehicles cannot be updated.']);
            }

            $isSecondHand = $vehicle->vehicle_condition === 'second_hand';
            $currentOdometer = $vehicle->current_odometer === null ? null : (float) $vehicle->current_odometer;
            $today = CarbonImmutable::now((string) config('app.timezone'))->toDateString();
            $odometerRules = ['nullable', 'numeric', 'min:0', 'max:9999999'];

            if ($currentOdometer !== null) {
                $odometerRules[] = 'lte:'.$currentOdometer;
            }

            $validated = Validator::make($input, [
                'acquisition_odometer' => $odometerRules,
                'maintenance_history_status' => [Rule::prohibitedIf(! $isSecondHand), 'nullable', Rule::in(array_keys(Vehicle::MAINTENANCE_HISTORY_STATUSES))],
                'last_verified_service_date' => [
                    Rule::prohibitedIf(! $isSecondHand || ($input['maintenance_history_status'] ?? null) === 'unavailable'),
                    Rule::requiredIf(($input['maintenance_history_status'] ?? null) === 'verified'),
                    'nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today,
                ],
                'last_verified_service_odometer' => [
                    Rule::prohibitedIf(! $isSecondHand || ($input['maintenance_history_status'] ?? null) === 'unavailable'),
                    ...$odometerRules,
                ],
                'known_maintenance_issues' => [Rule::prohibitedIf(! $isSecondHand), 'nullable', 'string', 'max:2000'],
                'change_reason' => ['nullable', 'string', 'max:500'],
            ], [
                'acquisition_odometer.lte' => 'The acquisition odometer cannot exceed the vehicle\'s current recorded odometer.',
                'last_verified_service_odometer.lte' => 'The last verified service odometer cannot exceed the vehicle\'s current recorded odometer.',
                'maintenance_history_status.prohibited' => 'Previous maintenance history applies only to second-hand vehicles.',
                'last_verified_service_date.prohibited' => 'A last verified service applies only to second-hand vehicles with available history.',
                'last_verified_service_odometer.prohibited' => 'A last verified service applies only to second-hand vehicles with available history.',
                'known_maintenance_issues.prohibited' => 'Known existing issues are recorded during second-hand intake.',
                'last_verified_service_date.required' => 'Verified history requires the last verified service date.',
            ])->validate();

            $fields = array_values(array_filter(
                ['acquisition_odometer', 'maintenance_history_status', 'last_verified_service_date', 'last_verified_service_odometer', 'known_maintenance_issues'],
                fn (string $field): bool => array_key_exists($field, $validated),
            ));
            $old = $vehicle->only($fields);
            $vehicle->fill(collect($validated)->only($fields)->all());
            $changed = array_keys($vehicle->getDirty());

            if ($changed === []) {
                return $vehicle;
            }

            $overwrites = array_filter($changed, fn (string $field): bool => $vehicle->getOriginal($field) !== null);
            $reason = $overwrites === [] ? null : $this->requireReason($input);
            $vehicle->save();

            $this->syncFirstServiceAnchor($vehicle, $user, in_array('acquisition_odometer', $changed, true));

            AuditLogService::log(
                module: self::AUDIT_MODULE,
                action: 'Vehicle Intake Recorded',
                description: "Recorded acquisition and intake details for vehicle #{$vehicle->id}.".($reason ? " Reason: {$reason}" : ''),
                record: $vehicle,
                oldValues: $old,
                newValues: $vehicle->only($fields),
            );

            return $vehicle;
        });
    }

    /**
     * A not-yet-completed first-service plan is anchored on the vehicle's acquisition. Recorded
     * acquisition values fill a missing anchor; a corrected acquisition odometer replaces it.
     */
    private function syncFirstServiceAnchor(Vehicle $vehicle, User $user, bool $odometerChanged): void
    {
        $plans = $vehicle->maintenancePlans()
            ->where('plan_type', VehicleMaintenancePlan::TYPE_FIRST_SERVICE)
            ->where('status', VehicleMaintenancePlan::STATUS_ACTIVE)
            ->whereNull('last_completed_maintenance_id')
            ->lockForUpdate()
            ->get();

        foreach ($plans as $plan) {
            if ($plan->anchor_date === null && $vehicle->acquisition_date !== null) {
                $plan->anchor_date = $vehicle->acquisition_date->toDateString();
            }

            if ($odometerChanged || $plan->anchor_odometer === null) {
                $plan->anchor_odometer = $vehicle->acquisition_odometer;
            }

            if ($plan->isDirty()) {
                $plan->updated_by = $user->getKey();
                $plan->save();
            }
        }
    }

    /**
     * Validate that a work order may be linked to the given plan.
     */
    public function assertPlanLinkable(?int $planId, int $vehicleId, ?int $ignoreMaintenanceId = null): void
    {
        if ($planId === null) {
            return;
        }

        $plan = VehicleMaintenancePlan::query()->lockForUpdate()->find($planId);

        if (! $plan || (int) $plan->vehicle_id !== $vehicleId) {
            throw ValidationException::withMessages(['vehicle_maintenance_plan_id' => 'The selected maintenance plan does not belong to this vehicle.']);
        }

        if ($plan->status !== VehicleMaintenancePlan::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['vehicle_maintenance_plan_id' => 'The selected maintenance plan is not active.']);
        }

        $openWorkOrder = $plan->maintenances()
            ->whereIn('status', ['Scheduled', 'In Progress'])
            ->whereNull('archived_at')
            ->when($ignoreMaintenanceId, fn ($query) => $query->whereKeyNot($ignoreMaintenanceId))
            ->exists();

        if ($openWorkOrder) {
            throw ValidationException::withMessages(['vehicle_maintenance_plan_id' => 'This maintenance plan already has an open work order.']);
        }
    }

    /**
     * Advance the linked plan when its work order is completed. Runs inside the caller's
     * transaction after the maintenance and vehicle rows are locked. Processing is idempotent:
     * a plan already advanced by this work order is left unchanged.
     */
    public function recordCompletion(Maintenance $maintenance, string $completionDate, mixed $serviceOdometer): void
    {
        if ($maintenance->vehicle_maintenance_plan_id === null) {
            return;
        }

        $plan = VehicleMaintenancePlan::query()->lockForUpdate()->find($maintenance->vehicle_maintenance_plan_id);

        if (! $plan) {
            return;
        }

        if ((int) $plan->last_completed_maintenance_id === (int) $maintenance->getKey()) {
            return;
        }

        if ($plan->status !== VehicleMaintenancePlan::STATUS_ACTIVE || (int) $plan->vehicle_id !== (int) $maintenance->vehicle_id) {
            throw ValidationException::withMessages(['vehicle_maintenance_plan_id' => 'The linked maintenance plan is no longer active for this vehicle.']);
        }

        $vehicle = Vehicle::query()->findOrFail($plan->vehicle_id);
        $odometer = $serviceOdometer === null || $serviceOdometer === '' ? null : (float) $serviceOdometer;

        if ($plan->hasMileageInterval() && $odometer === null) {
            throw ValidationException::withMessages(['odometer' => 'The actual service odometer is required to complete work linked to a mileage-based plan.']);
        }

        if ($odometer !== null) {
            $floors = array_filter([
                'the plan\'s previous service odometer' => $plan->anchor_odometer,
                'the acquisition odometer' => $vehicle->acquisition_odometer,
            ], fn (mixed $value): bool => $value !== null);

            foreach ($floors as $label => $floor) {
                if ($odometer < (float) $floor) {
                    throw ValidationException::withMessages(['odometer' => "The service odometer cannot be lower than {$label} (".number_format((float) $floor, 0).' km).']);
                }
            }
        }

        if ($plan->anchor_date !== null && $completionDate < $plan->anchor_date->toDateString()) {
            throw ValidationException::withMessages(['completion_date' => 'The completion date cannot be earlier than the plan\'s previous service date.']);
        }

        $old = $this->auditValues($plan);
        $plan->last_completed_maintenance_id = $maintenance->getKey();

        if ($plan->plan_type === VehicleMaintenancePlan::TYPE_FIRST_SERVICE) {
            $plan->status = VehicleMaintenancePlan::STATUS_COMPLETED;
            $plan->completed_at = now();
        } else {
            $plan->anchor_date = $completionDate;
            $plan->anchor_odometer = $odometer;
        }

        $plan->save();

        AuditLogService::log(
            module: self::AUDIT_MODULE,
            action: 'Maintenance Plan Service Completed',
            description: "Work order {$maintenance->maintenance_number} completed maintenance plan #{$plan->id}.",
            record: $plan,
            oldValues: $old,
            newValues: $this->auditValues($plan),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validatePlan(Vehicle $vehicle, array $input, ?VehicleMaintenancePlan $existing): array
    {
        $unit = $input['time_interval_unit'] ?? null;
        $maxTime = VehicleMaintenancePlan::MAX_TIME_INTERVAL[$unit] ?? 60;
        $today = CarbonImmutable::now((string) config('app.timezone'))->toDateString();
        $odometerRules = ['nullable', 'numeric', 'min:0', 'max:9999999'];

        if ($vehicle->current_odometer !== null) {
            $odometerRules[] = 'lte:'.(float) $vehicle->current_odometer;
        }

        $validated = Validator::make($input, [
            'plan_type' => ['required', Rule::in(array_keys(VehicleMaintenancePlan::TYPE_LABELS))],
            'time_interval_value' => ['nullable', 'integer', 'min:1', 'max:'.$maxTime, 'required_with:time_interval_unit', 'required_without:mileage_interval_km'],
            'time_interval_unit' => ['nullable', Rule::in(VehicleMaintenancePlan::TIME_UNITS), 'required_with:time_interval_value'],
            'preserve_month_end' => ['nullable', 'boolean', Rule::prohibitedIf($unit !== 'months' && filter_var($input['preserve_month_end'] ?? false, FILTER_VALIDATE_BOOLEAN))],
            'mileage_interval_km' => ['nullable', 'integer', 'min:1', 'max:'.VehicleMaintenancePlan::MAX_MILEAGE_INTERVAL_KM, 'required_without:time_interval_value'],
            'basis_source' => ['required', Rule::in(array_keys(VehicleMaintenancePlan::BASIS_SOURCES))],
            'basis_reference' => ['required', 'string', 'min:3', 'max:255'],
            'anchor_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'anchor_odometer' => $odometerRules,
        ], [
            'time_interval_value.required_without' => 'Configure a time interval, a mileage interval, or both.',
            'mileage_interval_km.required_without' => 'Configure a time interval, a mileage interval, or both.',
            'preserve_month_end.prohibited' => 'Month-end preservation is available only for monthly intervals.',
            'basis_reference.required' => 'Record where the interval comes from (for example the manual section or the assessment reference).',
            'anchor_odometer.lte' => 'The service anchor odometer cannot exceed the vehicle\'s current recorded odometer.',
        ])->validate();

        $validated['preserve_month_end'] = (bool) ($validated['preserve_month_end'] ?? false);

        foreach (['time_interval_value', 'time_interval_unit', 'mileage_interval_km', 'anchor_date', 'anchor_odometer'] as $field) {
            $validated[$field] = $validated[$field] ?? null;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requireReason(array $input): string
    {
        $reason = trim((string) ($input['change_reason'] ?? ''));

        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['change_reason' => 'Provide a reason (at least 5 characters) for changing recorded maintenance information.']);
        }

        return mb_substr($reason, 0, 500);
    }

    private function hasCompletedInspectionSinceAcquisition(Vehicle $vehicle): bool
    {
        return Maintenance::query()
            ->where('vehicle_id', $vehicle->getKey())
            ->where('status', 'Completed')
            ->where('maintenance_type', 'Inspection')
            ->whereNull('archived_at')
            ->when($vehicle->acquisition_date, fn ($query) => $query->whereDate('completion_date', '>=', $vehicle->acquisition_date->toDateString()))
            ->exists();
    }

    /**
     * @param  Collection<int, VehicleMaintenancePlan>  $plans
     * @return list<array{code: string, message: string}>
     */
    private function advisories(Vehicle $vehicle, $plans, bool $intakeRecommended): array
    {
        $advisories = [];
        $add = function (string $code, string $message) use (&$advisories): void {
            $advisories[] = ['code' => $code, 'message' => $message];
        };

        if ($vehicle->vehicle_condition === null) {
            $add('condition_not_recorded', 'Acquisition condition is not recorded, so the brand-new or second-hand workflow cannot be selected.');
        }

        if ($vehicle->acquisition_date === null) {
            $add('acquisition_date_not_recorded', 'Acquisition date is not recorded.');
        }

        if ($vehicle->acquisition_odometer === null) {
            $add('acquisition_odometer_not_recorded', 'Acquisition odometer is not recorded; it is not assumed to be zero.');
        }

        if ($vehicle->vehicle_condition === 'brand_new' && $plans->where('plan_type', VehicleMaintenancePlan::TYPE_FIRST_SERVICE)->isEmpty()) {
            $add('first_service_not_configured', 'No first-service plan is configured. Enter the interval from the manufacturer documentation or an authorized assessment.');
        }

        if ($vehicle->vehicle_condition === 'second_hand' && $vehicle->maintenance_history_status === null) {
            $add('history_not_recorded', 'Previous maintenance history has not been assessed; service history is unconfirmed.');
        }

        if ($intakeRecommended) {
            $add('intake_inspection_recommended', 'Intake inspection recommended: previous maintenance history is not verified. This is an advisory and does not restrict the vehicle.');
        }

        if ($plans->where('status', VehicleMaintenancePlan::STATUS_ACTIVE)->isEmpty()) {
            $add('no_active_plan', 'No active preventive maintenance plan is configured. No due date is calculated.');
        }

        foreach ($plans->where('status', VehicleMaintenancePlan::STATUS_ACTIVE) as $plan) {
            if ($plan->vehicle_condition !== null && $vehicle->vehicle_condition !== null && $plan->vehicle_condition !== $vehicle->vehicle_condition) {
                $add('condition_changed', "Plan #{$plan->id} was configured when the vehicle was recorded as ".(Vehicle::CONDITION_LABELS[$plan->vehicle_condition] ?? $plan->vehicle_condition).'. Review whether it still applies.');
            }
        }

        return $advisories;
    }

    /** @return array<string, mixed> */
    private function auditValues(VehicleMaintenancePlan $plan): array
    {
        return [
            'plan_type' => $plan->plan_type,
            'status' => $plan->status,
            'time_interval_value' => $plan->time_interval_value,
            'time_interval_unit' => $plan->time_interval_unit,
            'preserve_month_end' => (bool) $plan->preserve_month_end,
            'mileage_interval_km' => $plan->mileage_interval_km,
            'basis_source' => $plan->basis_source,
            'basis_reference' => $plan->basis_reference,
            'anchor_date' => $plan->anchor_date?->toDateString(),
            'anchor_odometer' => $plan->anchor_odometer === null ? null : (float) $plan->anchor_odometer,
            'last_completed_maintenance_id' => $plan->last_completed_maintenance_id,
        ];
    }
}
