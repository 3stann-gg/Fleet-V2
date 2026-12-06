<?php

namespace App\Services\Clinical1;

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AuditLogService;
use App\Services\FleetNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class TransportLifecycle
{
    public const CANCELLATION_REASONS = ['REQUEST_WITHDRAWN', 'PATIENT_UNAVAILABLE', 'DUPLICATE_REQUEST', 'OTHER_OPERATIONAL_REASON'];

    public function __construct(private readonly StatusOutbox $outbox) {}

    public static function milestonesEnabled(): bool
    {
        return config('clinical1.enabled') === true && config('clinical1.transport_milestones_enabled') === true;
    }

    public function confirm(Dispatch $dispatch, User $actor, string $milestone): void
    {
        abort_unless(self::milestonesEnabled() || $milestone === 'safe-stop', 404);
        abort_unless($actor->status === 'active', 403);

        DB::transaction(function () use ($dispatch, $actor, $milestone): void {
            $dispatch = Dispatch::query()->lockForUpdate()->findOrFail($dispatch->id);
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($dispatch->reservation_id);
            $dispatch->setRelation('reservation', $reservation);
            Gate::forUser($actor)->authorize('update', $dispatch);
            $receiptId = DB::table('clinical1_reservation_links')->where('reservation_id', $reservation->id)->value('receipt_id');
            abort_if($receiptId === null, 404);
            $receipt = DispatchReceipt::query()->lockForUpdate()->findOrFail($receiptId);

            abort_unless($dispatch->archived_at === null && $reservation->archived_at === null && $dispatch->trip_status === 'En Route'
                && $reservation->status === 'Scheduled' && $dispatch->started_at !== null && $dispatch->accepted_at !== null
                && $reservation->driver_id !== null && $reservation->vehicle_id !== null && $receipt->cancelled_at === null, 409,
                'Milestones require an active Clinic 1 trip.');
            abort_unless($dispatch->accepted_by !== null && (int) $reservation->driver?->user_id === (int) $dispatch->accepted_by, 409,
                'The currently assigned driver must have accepted the trip.');

            if ($milestone === 'safe-stop') {
                abort_unless($actor->hasRole('driver') && (int) $dispatch->accepted_by === (int) $actor->id
                    && $receipt->awaitingSafeStop() && $receipt->boarded_at === null, 409,
                    'Only the assigned driver can confirm a safe stop for a pending pre-boarding cancellation.');
                $receipt->driver_stop_confirmed_at = now();
                $receipt->save();
                $this->cancelLocked($receipt, $reservation, $dispatch, $receipt->cancellation_reason_code);
                AuditLogService::log('Dispatch Management', 'Confirmed', 'Driver confirmed the vehicle had stopped before cancellation.', $dispatch);

                return;
            }

            abort_if($receipt->cancellation_requested_at !== null, 409, 'A pre-boarding cancellation is awaiting a safe stop.');
            if ($milestone === 'pickup-arrival') {
                abort_if($receipt->pickup_arrived_at !== null, 409, 'Pickup arrival is already recorded.');
                $receipt->pickup_arrived_at = now();
                $receipt->save();
                $this->outbox->recordPickupArrival($receipt);
            } else {
                abort_unless($milestone === 'boarding' && $receipt->pickup_arrived_at !== null, 409,
                    'Record actual pickup arrival before confirming boarding.');
                abort_if($receipt->boarded_at !== null, 409, 'Boarding is already recorded.');
                $receipt->boarded_at = now();
                $receipt->save();
            }

            AuditLogService::log('Dispatch Management', 'Confirmed',
                $milestone === 'boarding' ? 'Confirmed Clinic 1 patient boarding.' : 'Confirmed Clinic 1 arrival at pickup.',
                $dispatch);
        }, 3);
    }

    /** @return array{external_id: string, status: string, driver_notification: string} */
    public function cancel(string $externalId, string $reference, ?string $reason): array
    {
        abort_unless(config('clinical1.enabled') === true && config('clinical1.cancellation_enabled') === true, 409);
        $identity = DispatchReceipt::query()->where('external_id', $externalId)->firstOrFail(['id']);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $reservationId = DB::table('clinical1_reservation_links')->where('receipt_id', $identity->id)->value('reservation_id');
            $dispatchId = $reservationId === null ? null : Dispatch::query()->where('reservation_id', $reservationId)->value('id');

            $result = DB::transaction(function () use ($identity, $reservationId, $dispatchId, $reference, $reason): ?array {
                $dispatch = $dispatchId === null ? null : Dispatch::query()->lockForUpdate()->find($dispatchId);
                $reservation = $reservationId === null ? null : Reservation::query()->lockForUpdate()->find($reservationId);
                $receipt = DispatchReceipt::query()->lockForUpdate()->findOrFail($identity->id);
                $currentLink = DB::table('clinical1_reservation_links')->where('receipt_id', $receipt->id)->lockForUpdate()->value('reservation_id');
                $currentDispatch = $reservation === null ? null : Dispatch::query()->where('reservation_id', $reservation->id)->lockForUpdate()->value('id');
                if ($currentLink !== $reservationId || $currentDispatch !== $dispatchId) {
                    return null;
                }

                abort_unless(hash_equals($receipt->request_ref, $reference), 409, 'Receipt reference does not match.');
                if ($receipt->cancelled_at === null && $receipt->cancellation_requested_at === null) {
                    $this->cancelLocked($receipt, $reservation, $dispatch, $reason);
                }

                return ['external_id' => $receipt->external_id,
                    'status' => $receipt->cancelled_at !== null ? 'CANCELLED' : 'CANCELLATION_PENDING',
                    'driver_notification' => $receipt->cancellation_notification_queued ? 'queued' : 'not_required'];
            }, 3);

            if ($result !== null) {
                return $result;
            }
        }

        abort(409, 'The transport changed concurrently. Retry cancellation.');
    }

    private function cancelLocked(DispatchReceipt $receipt, ?Reservation $reservation, ?Dispatch $dispatch, ?string $reason): void
    {
        abort_if($receipt->boarded_at !== null || ($reservation !== null && ! in_array($reservation->status, ['Pending', 'Approved', 'Scheduled'], true))
            || ($dispatch !== null && ! in_array($dispatch->trip_status, ['Pending', 'Assigned', 'En Route'], true)), 409,
            'Cancellation is unavailable after boarding or completion.');
        abort_if($reservation?->archived_at !== null || $dispatch?->archived_at !== null, 409,
            'Archived transports require manual review.');
        abort_if($dispatch?->trip_status === 'En Route' && $receipt->driver_stop_confirmed_at === null && ! self::milestonesEnabled(), 409,
            'An active transport requires the approved boarding confirmation workflow.');
        abort_if($this->outbox->cancellationNeedsReconciliation($receipt), 409,
            'An in-flight callback or reported pickup arrival requires manual cancellation reconciliation.');

        $vehicle = $dispatch?->trip_status === 'En Route'
            ? Vehicle::query()->lockForUpdate()->find($reservation?->vehicle_id) : null;
        $assigned = $reservation !== null && ($reservation->vehicle_id !== null || $reservation->driver_id !== null || $dispatch !== null);
        if ($assigned) {
            abort_unless(in_array($reason, self::CANCELLATION_REASONS, true), 422, 'A supported cancellation reason code is required.');
            if (! $receipt->cancellation_notification_queued) {
                $this->notifyDriver($reservation, $dispatch?->trip_status === 'En Route');
            }
        }

        if ($dispatch?->trip_status === 'En Route') {
            if ($receipt->driver_stop_confirmed_at === null) {
                $receipt->forceFill([
                    'cancellation_requested_at' => now(), 'cancellation_reason_code' => $reason,
                    'cancellation_notification_queued' => true,
                ])->save();

                AuditLogService::logSystem('Dispatch Management', 'Cancellation requested',
                    'Queued a Clinic 1 cancellation alert and held trip resources pending a driver-confirmed safe stop.', $dispatch);

                return;
            }
            $driver = Driver::query()->lockForUpdate()->find($reservation->driver_id);
            if ($vehicle?->status === 'On Trip') {
                $vehicle->update([
                    'status' => 'Available',
                    'readiness_status' => $vehicle->readiness_status === 'in_use' ? 'ready' : $vehicle->readiness_status,
                ]);
            }
            if ($driver?->status === 'On Duty' && ! $driver->archived_at) {
                $driver->update(['status' => 'Available']);
            }
        }
        $dispatch?->update(['trip_status' => 'Cancelled']);
        $reservation?->update(['status' => 'Cancelled', 'vehicle_id' => null, 'driver_id' => null]);
        $receipt->forceFill([
            'cancelled_at' => now(), 'cancellation_reason_code' => $reason, 'cancellation_notification_queued' => $assigned,
        ])->save();

        $this->outbox->holdCancelledReceipt($receipt);
        AuditLogService::logSystem('Dispatch Management', 'Cancelled',
            $assigned ? 'Cancelled Clinic 1 transport and queued an in-app alert for the assigned driver.' : 'Cancelled Clinic 1 transport before assignment.',
            $dispatch ?? $reservation);
    }

    private function notifyDriver(Reservation $reservation, bool $awaitingStop): void
    {
        $driver = Driver::query()->lockForUpdate()->find($reservation->driver_id);
        $user = User::query()->where('status', 'active')->where('role', 'driver')->find($driver?->user_id);
        abort_if($user === null, 409, 'The assigned driver cannot receive an in-app alert. Escalate to the dispatcher.');

        $notification = FleetNotificationService::createForUserWhenEnabled(
            $user, 'dispatchUpdates',
            $awaitingStop ? 'Clinic 1 cancellation requested' : 'Clinic 1 transport cancelled',
            $awaitingStop
                ? "Cancellation is pending for reservation {$reservation->reservation_number}. Do not board the patient. Stop safely and confirm the stop in Fleet."
                : "Reservation {$reservation->reservation_number} was cancelled before boarding. Contact the dispatcher for instructions.",
            "clinical1_cancellation:{$reservation->id}:driver:{$user->id}",
            link: route('dispatch', absolute: false),
        );
        abort_if($notification === null, 409, 'Driver notification could not be queued. Escalate to the dispatcher.');
    }
}
