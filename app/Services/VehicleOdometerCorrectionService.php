<?php

namespace App\Services;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOdometerCorrection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Four-eyes correction of a vehicle's current odometer (risk R-13).
 *
 * The current odometer is forward-only, so a mistyped high reading would block every later entry.
 * A user who may update vehicles requests a lower reading with a reason; a different user holding
 * vehicles.odometer_correction.approve approves or rejects it. Approval applies the reading only
 * if the odometer is still the one the request was made against. Recorded fuel, trip and
 * maintenance readings are never rewritten.
 */
class VehicleOdometerCorrectionService
{
    public const APPROVE_PERMISSION = 'vehicles.odometer_correction.approve';

    public function __construct(private VehicleOdometerService $odometer) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function request(Vehicle $vehicle, array $input, User $requester): VehicleOdometerCorrection
    {
        $validated = Validator::make($input, [
            'corrected_reading_km' => VehicleOdometerService::rules(required: true),
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'evidence_reference' => ['nullable', 'string', 'max:255'],
        ], [], [
            'corrected_reading_km' => 'corrected reading',
        ])->validate();

        return DB::transaction(function () use ($vehicle, $validated, $requester): VehicleOdometerCorrection {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);
            $current = $this->odometer->reliableReading($vehicle);
            $corrected = round((float) $validated['corrected_reading_km'], 2);

            if ($vehicle->archived_at !== null) {
                throw ValidationException::withMessages(['vehicle' => 'Archived vehicles cannot receive odometer corrections.']);
            }

            if ($current === null) {
                throw ValidationException::withMessages(['corrected_reading_km' => 'This vehicle has no confirmed odometer reading. Record the reading through a normal vehicle update instead.']);
            }

            if ($corrected >= $current) {
                throw ValidationException::withMessages(['corrected_reading_km' => 'A correction must be lower than the current reading ('.$this->format($current).' km). Higher readings are recorded through the normal workflows.']);
            }

            if ($vehicle->odometerCorrections()->where('status', VehicleOdometerCorrection::STATUS_PENDING)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['vehicle' => 'This vehicle already has an odometer correction waiting for approval.']);
            }

            $correction = new VehicleOdometerCorrection;
            $correction->forceFill([
                'vehicle_id' => $vehicle->id,
                'status' => VehicleOdometerCorrection::STATUS_PENDING,
                'current_reading_km' => $current,
                'current_source' => $vehicle->odometer_source,
                'current_recorded_at' => $vehicle->odometer_recorded_at,
                'corrected_reading_km' => $corrected,
                'reason' => trim((string) $validated['reason']),
                'evidence_reference' => filled($validated['evidence_reference'] ?? null) ? trim((string) $validated['evidence_reference']) : null,
                'requested_by' => $requester->id,
            ])->save();

            AuditLogService::log(
                module: 'Vehicle Management',
                action: 'Odometer Correction Requested',
                description: "Requested an odometer correction for vehicle {$this->label($vehicle)} from {$this->format($current)} km to {$this->format($corrected)} km.",
                record: $vehicle,
                newValues: $this->auditValues($correction),
            );

            return $correction;
        });
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function approve(VehicleOdometerCorrection $correction, User $reviewer, ?string $note = null): VehicleOdometerCorrection
    {
        return DB::transaction(function () use ($correction, $reviewer, $note): VehicleOdometerCorrection {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($correction->vehicle_id);
            $correction = $this->lockPendingForReview($correction, $reviewer);
            $current = $this->odometer->reliableReading($vehicle);

            if ($current === null || round($current, 2) !== round((float) $correction->current_reading_km, 2)) {
                throw ValidationException::withMessages(['correction' => 'The odometer changed after this request was made (now '
                    .($current === null ? 'unknown' : $this->format($current).' km')
                    .'). Reject this request and submit a new one against the current reading.']);
            }

            $before = ['current_odometer' => $current, 'odometer_source' => $vehicle->odometer_source];
            $this->odometer->applyCorrection($vehicle, (float) $correction->corrected_reading_km, now());
            $this->review($correction, VehicleOdometerCorrection::STATUS_APPROVED, $reviewer, $note);

            AuditLogService::log(
                module: 'Vehicle Management',
                action: 'Odometer Correction Approved',
                description: "Approved odometer correction #{$correction->id} for vehicle {$this->label($vehicle)}: {$this->format($current)} km to {$this->format((float) $correction->corrected_reading_km)} km.",
                record: $vehicle,
                oldValues: $before,
                newValues: ['current_odometer' => (float) $vehicle->current_odometer, 'odometer_source' => $vehicle->odometer_source] + $this->auditValues($correction),
            );

            return $correction;
        });
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function reject(VehicleOdometerCorrection $correction, User $reviewer, ?string $note): VehicleOdometerCorrection
    {
        $validated = Validator::make(['review_note' => $note], [
            'review_note' => ['required', 'string', 'min:5', 'max:1000'],
        ])->validate();

        return DB::transaction(function () use ($correction, $reviewer, $validated): VehicleOdometerCorrection {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($correction->vehicle_id);
            $correction = $this->lockPendingForReview($correction, $reviewer);
            $this->review($correction, VehicleOdometerCorrection::STATUS_REJECTED, $reviewer, $validated['review_note']);

            AuditLogService::log(
                module: 'Vehicle Management',
                action: 'Odometer Correction Rejected',
                description: "Rejected odometer correction #{$correction->id} for vehicle {$this->label($vehicle)}.",
                record: $vehicle,
                newValues: $this->auditValues($correction),
            );

            return $correction;
        });
    }

    public function canRequest(User $user): bool
    {
        return $user->hasPermission('vehicles.update');
    }

    public function canReview(User $user, VehicleOdometerCorrection $correction): bool
    {
        return $user->hasPermission(self::APPROVE_PERMISSION) && (int) $correction->requested_by !== (int) $user->id;
    }

    /**
     * Correction state for the vehicle details panel.
     *
     * @return array{can_request: bool, pending: ?array<string, mixed>, history: list<array<string, mixed>>}
     */
    public function present(Vehicle $vehicle, User $user): array
    {
        $corrections = $vehicle->odometerCorrections()
            ->with(['requester:id,name', 'reviewer:id,name'])
            ->latest('id')
            ->limit(6)
            ->get();
        $pending = $corrections->firstWhere('status', VehicleOdometerCorrection::STATUS_PENDING);

        return [
            'can_request' => $pending === null && $vehicle->archived_at === null
                && $this->canRequest($user) && $this->odometer->reliableReading($vehicle) !== null,
            'pending' => $pending === null ? null : $this->presentOne($pending) + [
                'can_review' => $this->canReview($user, $pending),
                'review_blocked_reason' => $user->hasPermission(self::APPROVE_PERMISSION) && ! $this->canReview($user, $pending)
                    ? 'You requested this correction, so a different approver must review it.'
                    : null,
            ],
            'history' => $corrections->reject(fn (VehicleOdometerCorrection $correction): bool => $correction->isPending())
                ->take(5)
                ->map(fn (VehicleOdometerCorrection $correction): array => $this->presentOne($correction))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentOne(VehicleOdometerCorrection $correction): array
    {
        return [
            'id' => $correction->id,
            'status' => $correction->status,
            'status_label' => VehicleOdometerCorrection::STATUS_LABELS[$correction->status] ?? $correction->status,
            'current_reading_km' => (float) $correction->current_reading_km,
            'corrected_reading_km' => (float) $correction->corrected_reading_km,
            'reason' => $correction->reason,
            'evidence_reference' => $correction->evidence_reference,
            'requested_by' => $correction->requester?->name,
            'requested_at' => $correction->created_at?->toIso8601String(),
            'reviewed_by' => $correction->reviewer?->name,
            'reviewed_at' => $correction->reviewed_at?->toIso8601String(),
            'review_note' => $correction->review_note,
        ];
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private function lockPendingForReview(VehicleOdometerCorrection $correction, User $reviewer): VehicleOdometerCorrection
    {
        $correction = VehicleOdometerCorrection::query()->lockForUpdate()->findOrFail($correction->id);

        if (! $reviewer->hasPermission(self::APPROVE_PERMISSION)) {
            throw new AuthorizationException('You are not allowed to review odometer corrections.');
        }

        if ((int) $correction->requested_by === (int) $reviewer->id) {
            throw new AuthorizationException('You requested this correction, so a different approver must review it.');
        }

        if (! $correction->isPending()) {
            throw ValidationException::withMessages(['correction' => 'This odometer correction has already been reviewed.']);
        }

        return $correction;
    }

    private function review(VehicleOdometerCorrection $correction, string $status, User $reviewer, ?string $note): void
    {
        $correction->forceFill([
            'status' => $status,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => filled($note) ? trim((string) $note) : null,
        ])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditValues(VehicleOdometerCorrection $correction): array
    {
        return [
            'odometer_correction_id' => $correction->id,
            'correction_status' => $correction->status,
            'requested_reading_km' => (float) $correction->current_reading_km,
            'corrected_reading_km' => (float) $correction->corrected_reading_km,
            'reason' => $correction->reason,
            'evidence_reference' => $correction->evidence_reference,
            'requested_by' => $correction->requested_by,
            'reviewed_by' => $correction->reviewed_by,
            'review_note' => $correction->review_note,
        ];
    }

    private function label(Vehicle $vehicle): string
    {
        return $vehicle->plate_number ?: trim("{$vehicle->brand} {$vehicle->model}") ?: "#{$vehicle->id}";
    }

    private function format(float $value): string
    {
        return number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2);
    }
}
