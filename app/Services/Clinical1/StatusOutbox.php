<?php

namespace App\Services\Clinical1;

use App\Exceptions\Clinical1\StatusWebhookFailure;
use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Reservation;
use App\Services\AuditLogService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

final class StatusOutbox
{
    private const BACKOFF_SECONDS = [30, 120, 600, 1800];

    private const MAX_ATTEMPTS = 5;

    private const DELIVERABLE_STATUSES = ['ACCEPTED', 'DISPATCHED'];

    public function recordApproval(Reservation $reservation): void
    {
        if ($reservation->status === 'Approved' && ($reservation->getPrevious()['status'] ?? null) === 'Pending') {
            $this->record($reservation, 'REQUESTED', 'ACCEPTED');
        }
    }

    public function recordTripStart(Reservation $reservation, Dispatch $dispatch): void
    {
        if ($dispatch->trip_status === 'En Route' && ($dispatch->getPrevious()['trip_status'] ?? null) === 'Assigned'
            && $dispatch->started_at !== null && (int) $dispatch->reservation_id === (int) $reservation->id) {
            $this->record($reservation, 'ACCEPTED', 'DISPATCHED');
        }
    }

    private function record(Reservation $reservation, string $previous, string $status): void
    {
        if (config('clinical1.enabled') !== true || config('clinical1.status_outbox_enabled') !== true) {
            return;
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Clinic 1 events must be recorded in the Fleet transition transaction.');
        }

        $receiptId = DB::table('clinical1_reservation_links')->where('reservation_id', $reservation->id)->value('receipt_id');
        if ($receiptId === null) {
            return;
        }
        $receipt = DispatchReceipt::query()->lockForUpdate()->findOrFail($receiptId);
        $events = $this->events()->where('receipt_id', $receiptId);
        if ((clone $events)->where('status', $status)->exists()) {
            return;
        }
        if ($previous === 'REQUESTED' ? $receipt->status !== $previous : ! $events->where('status', $previous)->exists()) {
            return;
        }

        $event = new StatusEvent((string) Str::uuid(), $receipt->external_id, $previous, $status);
        $this->events()->insert([
            'receipt_id' => $receiptId,
            'event_id' => $event->eventId,
            'status' => $status,
            'body' => $event->body(),
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function deliveryEnabled(): bool
    {
        return config('clinical1.enabled') === true && config('clinical1.status_outbox_enabled') === true
            && config('clinical1.status_webhook_enabled') === true;
    }

    public function deliverNext(StatusWebhookClient $client): bool
    {
        if (! $this->deliveryEnabled() || ($event = $this->claim()) === null) {
            return false;
        }

        try {
            $payload = json_decode($event->body, true, 4);
            $receipt = DispatchReceipt::query()->find($event->receipt_id, ['external_id']);
            if (! is_array($payload) || count($payload) !== 3 || $receipt === null
                || ($payload['event_id'] ?? null) !== $event->event_id || ($payload['external_id'] ?? null) !== $receipt->external_id
                || ($payload['status'] ?? null) !== $event->status) {
                throw new StatusWebhookFailure('The saved Clinic 1 event does not match its receipt.');
            }

            $client->deliverPayload($event->body, $event->status);
            $result = ['delivered_at' => now(), 'failure_code' => null];
        } catch (StatusWebhookFailure $failure) {
            $result = $failure->retryable && $event->attempts < self::MAX_ATTEMPTS
                ? ['available_at' => now()->addSeconds(self::BACKOFF_SECONDS[$event->attempts - 1]), 'failure_code' => 'retryable_delivery']
                : ['failed_at' => now(), 'failure_code' => $failure->retryable ? 'attempts_exhausted' : 'reconciliation_required'];
        }

        $this->events()->where('id', $event->id)->where('claim_token', $event->claim_token)
            ->update($result + ['claim_token' => null, 'leased_until' => null, 'updated_at' => now()]);

        return true;
    }

    public function reconcileAcknowledged(string $eventId, string $status, string $evidence): bool
    {
        if (config('clinical1.enabled') !== true || config('clinical1.status_outbox_enabled') !== true) {
            return false;
        }
        if (! Str::isUuid($eventId) || ! in_array($status, self::DELIVERABLE_STATUSES, true)
            || preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $evidence) !== 1) {
            throw ValidationException::withMessages(['event' => 'Provide the confirmed event UUID, status, and opaque change record reference.']);
        }

        return DB::transaction(function () use ($eventId, $status, $evidence): bool {
            $updated = $this->events()->where('event_id', $eventId)->where('status', $status)
                ->whereNotNull('failed_at')->whereNull('delivered_at')->whereNull('claim_token')
                ->update([
                    'delivered_at' => now(),
                    'failure_code' => 'operator_reconciled',
                    'updated_at' => now(),
                ]);

            if ($updated === 1) {
                AuditLogService::logSystem(
                    'Clinic 1', 'Reconciled', "Reconciled Clinic 1 status event {$eventId}.",
                    newValues: ['status' => $status, 'change_record' => $evidence],
                );
            }

            return $updated === 1;
        });
    }

    private function claim(): ?stdClass
    {
        return DB::transaction(function (): ?stdClass {
            $now = now();
            $available = $this->events()->whereIn('status', self::DELIVERABLE_STATUSES)
                ->whereNull('delivered_at')->whereNull('failed_at')
                ->where(fn (Builder $query) => $query->whereNull('leased_until')->orWhere('leased_until', '<=', $now));
            (clone $available)->where('attempts', '>=', self::MAX_ATTEMPTS)->update([
                'failed_at' => $now,
                'failure_code' => 'unconfirmed_delivery',
                'claim_token' => null,
                'leased_until' => null,
                'updated_at' => $now,
            ]);

            $event = $available->where('available_at', '<=', $now)
                ->whereNotExists(function (Builder $query): void {
                    $query->selectRaw('1')->from('clinical1_status_outbox as predecessor')
                        ->whereColumn('predecessor.receipt_id', 'clinical1_status_outbox.receipt_id')
                        ->whereColumn('predecessor.id', '<', 'clinical1_status_outbox.id')
                        ->whereNull('predecessor.delivered_at');
                })->orderBy('id')->lockForUpdate()->first();
            if ($event === null) {
                return null;
            }

            $event->claim_token = (string) Str::uuid();
            $event->attempts++;
            $this->events()->where('id', $event->id)->update([
                'claim_token' => $event->claim_token,
                'attempts' => $event->attempts,
                'leased_until' => $now->copy()->addMinute(),
                'updated_at' => $now,
            ]);

            return $event;
        }, 3);
    }

    private function events(): Builder
    {
        return DB::table('clinical1_status_outbox');
    }
}
