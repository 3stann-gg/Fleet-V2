<?php

namespace App\Services\Clinical1;

use App\Exceptions\Clinical1\StatusWebhookFailure;
use App\Models\Clinical1\DispatchReceipt;
use App\Models\Reservation;
use App\Services\AuditLogService;
use Carbon\CarbonInterface;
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

    private const DELIVERABLE_STATUSES = ['ACCEPTED', 'DISPATCHED', 'ARRIVED', 'COMPLETED'];

    private const BOARDING = 'BOARDING';

    public function recordApproval(Reservation $reservation): void
    {
        if ($reservation->status === 'Approved' && ($reservation->getPrevious()['status'] ?? null) === 'Pending') {
            $this->recordApprovalForReceipt($reservation);
        }
    }

    public function recordPickupDeparture(DispatchReceipt $receipt): void
    {
        $this->recordMilestone($receipt, $receipt->pickup_departed_at, 'ACCEPTED', 'DISPATCHED');
    }

    public function recordPickupArrival(DispatchReceipt $receipt): void
    {
        $this->recordMilestone($receipt, $receipt->pickup_arrived_at, 'DISPATCHED', 'ARRIVED');
    }

    public function recordBoarding(DispatchReceipt $receipt): void
    {
        $this->recordMilestone($receipt, $receipt->boarded_at, 'ARRIVED', self::BOARDING);
    }

    public function recordSafeDelivery(DispatchReceipt $receipt): void
    {
        $this->recordMilestone($receipt, $receipt->safe_delivered_at, self::BOARDING, 'COMPLETED');
    }

    private function recordMilestone(DispatchReceipt $receipt, ?CarbonInterface $confirmedAt, string $previous, string $status): void
    {
        if (config('clinical1.enabled') !== true || config('clinical1.status_outbox_enabled') !== true) {
            return;
        }
        if (DB::transactionLevel() === 0 || $confirmedAt === null) {
            throw new LogicException('Record the Clinic 1 event with its explicit milestone.');
        }

        $events = $this->events()->where('receipt_id', $receipt->id);
        if ($receipt->cancelled_at !== null || $receipt->awaitingSafeStop()
            || ! (clone $events)->where('status', $previous)->exists() || $events->where('status', $status)->exists()) {
            return;
        }

        $this->persist($receipt, $previous, $status);
    }

    public function cancellationNeedsReconciliation(DispatchReceipt $receipt): bool
    {
        $events = $this->events()->where('receipt_id', $receipt->id)->where(function (Builder $query): void {
            $query->whereNotNull('claim_token')->orWhere(fn (Builder $event) => $event
                ->whereIn('status', ['DISPATCHED', 'ARRIVED'])->where('attempts', '>', 0)->whereNull('delivered_at'));
        });

        return $events->lockForUpdate()->first(['id']) !== null;
    }

    public function holdCancelledReceipt(DispatchReceipt $receipt): void
    {
        $this->events()->where('receipt_id', $receipt->id)->whereNull('delivered_at')->whereNull('failed_at')->update([
            'failed_at' => now(), 'failure_code' => 'superseded_by_cancellation', 'claim_token' => null,
            'leased_until' => null, 'updated_at' => now(),
        ]);
    }

    private function recordApprovalForReceipt(Reservation $reservation): void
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
        if ($receipt->status === 'REQUESTED' && ! $receipt->awaitingSafeStop()
            && ! $this->events()->where('receipt_id', $receiptId)->where('status', 'ACCEPTED')->exists()) {
            $this->persist($receipt, 'REQUESTED', 'ACCEPTED');
        }
    }

    private function persist(DispatchReceipt $receipt, string $previous, string $status): void
    {
        $eventId = (string) Str::uuid();
        $body = $status === self::BOARDING
            ? json_encode($this->boardingPayload($receipt, $eventId), JSON_THROW_ON_ERROR)
            : (new StatusEvent($eventId, $receipt->external_id, $status === 'COMPLETED' ? 'ARRIVED' : $previous, $status))->body();
        $this->events()->insert([
            'receipt_id' => $receipt->id,
            'event_id' => $eventId,
            'status' => $status,
            'body' => $body,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{event_id: string, external_id: string, event_type: string, boarded_at: ?string} */
    private function boardingPayload(DispatchReceipt $receipt, string $eventId): array
    {
        return [
            'event_id' => $eventId,
            'external_id' => $receipt->external_id,
            'event_type' => 'PATIENT_BOARDED',
            'boarded_at' => $receipt->boarded_at?->utc()->toIso8601String(),
        ];
    }

    /**
     * Outbound delivery fails closed unless lifecycle and boarding delivery are approved together,
     * so the provider is never told a transport progressed past ARRIVED without the boarding event.
     */
    public function deliveryEnabled(): bool
    {
        return config('clinical1.enabled') === true && config('clinical1.status_outbox_enabled') === true
            && config('clinical1.status_webhook_enabled') === true && config('clinical1.lifecycle_delivery_approved') === true
            && ActivationConfiguration::isCompatible();
    }

    /**
     * Read-only diagnostics for events that are neither delivered nor dead-lettered, with the reason each one waits.
     *
     * @return list<array{event_id: string, receipt_id: int, status: string, attempts: int, reason: string}>
     */
    public function heldEvents(int $limit = 50): array
    {
        $events = $this->events()->whereNull('delivered_at')->whereNull('failed_at')->orderBy('id')->limit($limit)
            ->get(['id', 'event_id', 'receipt_id', 'status', 'attempts', 'available_at', 'leased_until']);
        $receipts = DispatchReceipt::query()->whereKey($events->pluck('receipt_id')->unique()->all())
            ->get(['id', 'cancelled_at', 'cancellation_requested_at'])->keyBy('id');
        $deliveryEnabled = $this->deliveryEnabled();
        $now = now();

        return $events->map(function (stdClass $event) use ($receipts, $deliveryEnabled, $now): array {
            $receipt = $receipts->get($event->receipt_id);
            $predecessor = $this->events()->where('receipt_id', $event->receipt_id)->where('id', '<', $event->id)
                ->whereNull('delivered_at')->orderBy('id')->first(['status', 'failed_at']);

            $reason = match (true) {
                $receipt === null || $receipt->cancelled_at !== null || $receipt->awaitingSafeStop() => 'cancellation_disposition',
                $predecessor !== null => ($predecessor->failed_at !== null ? 'predecessor_failed:' : 'predecessor_pending:').$predecessor->status,
                $event->status === self::BOARDING && config('clinical1.boarding_delivery_approved') !== true => 'boarding_delivery_disabled',
                ! $deliveryEnabled => ActivationConfiguration::isCompatible() ? 'delivery_disabled' : 'incompatible_configuration',
                $event->leased_until !== null && $now->lessThan($event->leased_until) => 'in_flight',
                $now->lessThan($event->available_at) => 'retry_scheduled',
                default => 'ready',
            };

            return [
                'event_id' => $event->event_id,
                'receipt_id' => (int) $event->receipt_id,
                'status' => $event->status,
                'attempts' => (int) $event->attempts,
                'reason' => $reason,
            ];
        })->values()->all();
    }

    public function deliverNext(StatusWebhookClient $client): bool
    {
        if (! $this->deliveryEnabled() || ($event = $this->claim()) === null) {
            return false;
        }

        try {
            $payload = json_decode($event->body, true, 4);
            $receipt = DispatchReceipt::query()->find($event->receipt_id, [
                'external_id', 'cancelled_at', 'cancellation_requested_at',
                'pickup_departed_at', 'pickup_arrived_at', 'boarded_at', 'safe_delivered_at',
            ]);
            if ($receipt === null || $receipt->cancelled_at !== null || $receipt->awaitingSafeStop()) {
                throw new StatusWebhookFailure('The saved Clinic 1 event does not match its receipt.');
            }
            $expectedPayload = $event->status === self::BOARDING
                ? $this->boardingPayload($receipt, $event->event_id)
                : ['event_id' => $event->event_id, 'external_id' => $receipt->external_id, 'status' => $event->status];
            $hasConfirmation = match ($event->status) {
                'DISPATCHED' => $receipt->pickup_departed_at !== null,
                'ARRIVED' => $receipt->pickup_arrived_at !== null,
                self::BOARDING => $receipt->boarded_at !== null,
                'COMPLETED' => $receipt->safe_delivered_at !== null,
                default => true,
            };
            if (! $hasConfirmation || $payload !== $expectedPayload) {
                throw new StatusWebhookFailure('The saved Clinic 1 event does not match its receipt.');
            }

            if (! $this->events()->where('id', $event->id)->where('claim_token', $event->claim_token)
                ->where('leased_until', '>', now())->exists()) {
                return true;
            }

            if ($event->status === self::BOARDING) {
                $client->deliverBoarding($event->body, $event->event_id);
            } else {
                $client->deliverPayload($event->body, $event->status);
            }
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
        if (! Str::isUuid($eventId) || ! in_array($status, [...self::DELIVERABLE_STATUSES, self::BOARDING], true)
            || preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $evidence) !== 1) {
            throw ValidationException::withMessages(['event' => 'Provide the confirmed event UUID, status, and opaque change record reference.']);
        }

        $event = $this->events()->where('event_id', $eventId)->where('status', $status)->first(['receipt_id']);
        if ($event === null) {
            return false;
        }

        return DB::transaction(function () use ($event, $eventId, $status, $evidence): bool {
            $receipt = DispatchReceipt::query()->lockForUpdate()->find($event->receipt_id);
            if ($receipt === null || $receipt->cancelled_at !== null || $receipt->awaitingSafeStop()) {
                return false;
            }

            // Only an attempted, dead-lettered delivery can be reconciled; an untried event stays held.
            $updated = $this->events()->where('event_id', $eventId)->where('status', $status)->where('attempts', '>', 0)
                ->whereNotNull('failed_at')->whereNull('delivered_at')->whereNull('claim_token')
                ->where('failure_code', '!=', 'superseded_by_cancellation')->update([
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
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = $this->availableEvents(now())->whereExists(function (Builder $query): void {
                $query->selectRaw('1')->from('clinical1_dispatch_receipts as receipt')
                    ->whereColumn('receipt.id', 'clinical1_status_outbox.receipt_id')
                    ->whereNull('receipt.cancelled_at')->whereNull('receipt.cancellation_requested_at');
            })->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('clinical1_status_outbox as predecessor')
                    ->whereColumn('predecessor.receipt_id', 'clinical1_status_outbox.receipt_id')
                    ->whereColumn('predecessor.id', '<', 'clinical1_status_outbox.id')
                    ->whereNull('predecessor.delivered_at');
            })->orderBy('id')->first(['id', 'receipt_id']);
            if ($candidate === null) {
                return null;
            }

            $event = DB::transaction(fn (): ?stdClass => $this->claimForReceipt($candidate), 3);
            if ($event !== null) {
                return $event;
            }
        }

        return null;
    }

    private function claimForReceipt(stdClass $candidate): ?stdClass
    {
        $receipt = DispatchReceipt::query()->lockForUpdate()->find($candidate->receipt_id);
        if ($receipt === null || $receipt->cancelled_at !== null || $receipt->awaitingSafeStop()) {
            return null;
        }

        $now = now();
        $event = $this->availableEvents($now)->where('id', $candidate->id)->where('receipt_id', $receipt->id)
            ->lockForUpdate()->first();
        if ($event === null || $this->events()->where('receipt_id', $receipt->id)->where('id', '<', $event->id)
            ->whereNull('delivered_at')->lockForUpdate()->first(['id']) !== null) {
            return null;
        }
        if ($event->attempts >= self::MAX_ATTEMPTS) {
            $this->events()->where('id', $event->id)->update([
                'failed_at' => $now, 'failure_code' => 'unconfirmed_delivery',
                'claim_token' => null, 'leased_until' => null, 'updated_at' => $now,
            ]);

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
    }

    private function availableEvents(CarbonInterface $now): Builder
    {
        $statuses = config('clinical1.boarding_delivery_approved') === true
            ? [...self::DELIVERABLE_STATUSES, self::BOARDING]
            : self::DELIVERABLE_STATUSES;

        return $this->events()->whereIn('status', $statuses)
            ->whereNull('delivered_at')->whereNull('failed_at')->where('available_at', '<=', $now)
            ->where(fn (Builder $query) => $query->whereNull('leased_until')->orWhere('leased_until', '<=', $now));
    }

    private function events(): Builder
    {
        return DB::table('clinical1_status_outbox');
    }
}
