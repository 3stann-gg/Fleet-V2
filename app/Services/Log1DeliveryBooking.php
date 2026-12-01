<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\User;
use App\Support\Log1ReservationIdentity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Log1DeliveryBooking
{
    public function __construct(private ReservationNumberAllocator $numbers) {}

    public function enabled(): bool
    {
        return config('services.log1.enabled') && config('services.log1.delivery_booking_enabled');
    }

    public function source(): ?string
    {
        return match (rtrim((string) config('services.log1.outbound.base_url'), '/')) {
            'https://supply.djnrmhs.com/api/v1/integrations' => 'log1-production',
            'https://supply-staging-hims2.hostforgeplatforms.com/api/v1/integrations' => 'log1-staging',
            default => null,
        };
    }

    public function storageReady(): bool
    {
        return Schema::hasTable('log1_delivery_reservations');
    }

    public function canCreate(): bool
    {
        return $this->storageReady() && $this->numbers->storageReady()
            && Schema::hasColumn('reservations', 'log1_delivery_identity');
    }

    public function linkedReservation(string $source, string $deliveryId): ?Reservation
    {
        $id = $this->link($source, $deliveryId)->value('reservation_id');

        return $id === null ? null : Reservation::findOrFail($id);
    }

    /** @return list<string> */
    public function blockers(array $delivery): array
    {
        $blockers = $delivery['scheduling_blockers'];
        if ($delivery['status'] !== 'ready_for_scheduling') {
            $blockers[] = 'delivery_not_ready';
        }

        $locations = array_unique(array_column($delivery['items'], 'pickup_location'), SORT_STRING);
        if ($locations === [] || in_array(null, $locations, true)) {
            $blockers[] = 'pickup_unresolved';
        }
        if (count(array_filter($locations, fn ($location) => $location !== null)) > 1) {
            $blockers[] = 'multiple_pickup_locations';
        }

        if (collect([$delivery['destination']['address'], $delivery['destination']['location'], $delivery['destination']['department'] ?? $delivery['department'], ...$locations])
            ->contains(fn ($location) => $location !== null && mb_strlen($location) > 255)) {
            $blockers[] = 'location_too_long';
        }
        if (! array_key_exists(Reservation::canonicalPriority($delivery['urgency']) ?? '', Reservation::PRIORITY_LABELS)) {
            $blockers[] = 'urgency_unrecognized';
        }

        return $blockers;
    }

    public function reviewToken(string $source, array $delivery): string
    {
        $items = array_map(
            fn (array $item) => json_encode([$item['sku'], $item['name'], $item['quantity'], $item['unit'], $item['pickup_location']], JSON_THROW_ON_ERROR),
            $delivery['items'],
        );
        sort($items, SORT_STRING);

        return hash_hmac('sha256', json_encode([
            'log1-review-v1', $source, $delivery['delivery_id'], $delivery['status'], $delivery['supply_status'],
            $delivery['delivery_method'], $delivery['department'], $delivery['urgency'], $delivery['required_date'],
            $delivery['issued_at'], $delivery['acknowledged_at'], $delivery['destination']['department'],
            $delivery['destination']['address'], $delivery['destination']['location'], $delivery['delivery_time_window'],
            $items,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function intentDigest(array $input): string
    {
        return hash('sha256', implode('|', [$input['review_token'], $input['schedule_date'], $input['schedule_time']]));
    }

    /** @return array{reservation: Reservation, created: bool, conflict: bool}|null */
    public function replay(string $source, string $deliveryId, string $intentDigest): ?array
    {
        $existing = $this->link($source, $deliveryId)->first();

        return $existing === null ? null : $this->existing($existing->reservation_id, $existing->intent_digest, $intentDigest);
    }

    /** @return array{reservation: Reservation, created: bool, conflict: bool} */
    public function create(string $source, array $delivery, array $input, string $intentDigest, User $dispatcher, bool $requireApproval): array
    {
        $deliveryId = $delivery['delivery_id'];

        return DB::transaction(function () use ($source, $deliveryId, $delivery, $input, $intentDigest, $dispatcher, $requireApproval): array {
            // The unique index serializes concurrent claims. Writing first also acquires SQLite's write lock.
            DB::table('log1_delivery_reservations')->upsert([
                ['source' => $source, 'delivery_id' => $deliveryId, 'intent_digest' => $intentDigest],
            ], ['source', 'delivery_id'], ['source']);

            $link = $this->link($source, $deliveryId);
            $existing = $link->lockForUpdate()->first();
            if ($existing->reservation_id !== null) {
                return $this->existing($existing->reservation_id, $existing->intent_digest, $intentDigest);
            }

            $reservation = new Reservation([
                'reservation_number' => $this->numbers->allocate(),
                'request_type' => 'medical_supply_delivery',
                'requested_by' => $dispatcher->id,
                'department' => $dispatcher->department,
                'pickup_location' => $delivery['items'][0]['pickup_location'],
                'destination' => $delivery['destination']['address'],
                'priority' => Reservation::canonicalPriority($delivery['urgency']),
                'schedule_date' => $input['schedule_date'],
                'schedule_time' => $input['schedule_time'],
                'status' => $requireApproval ? 'Pending' : 'Approved',
            ]);
            if (! $reservation->forceFill(['log1_delivery_identity' => Log1ReservationIdentity::digest($source, $deliveryId)])->save()) {
                throw new \RuntimeException('Could not save the LOG 1 reservation identity.');
            }
            $link->update([
                'reservation_id' => $reservation->id,
                'receiving_department' => $delivery['destination']['department'] ?? $delivery['department'],
                'receiving_point' => $delivery['destination']['location'],
            ]);

            AuditLogService::log(
                module: 'Reservation Management',
                action: 'Created',
                description: Log1ReservationIdentity::CREATION_DESCRIPTION.$reservation->reservation_number.'.',
                record: $reservation,
            );

            return ['reservation' => $reservation, 'created' => true, 'conflict' => false];
        }, 3);
    }

    /** @return array{reservation: Reservation, created: bool, conflict: bool} */
    private function existing(int $id, string $storedDigest, string $intentDigest): array
    {
        return [
            'reservation' => Reservation::findOrFail($id),
            'created' => false,
            'conflict' => ! hash_equals($storedDigest, $intentDigest),
        ];
    }

    private function link(string $source, string $deliveryId): Builder
    {
        return DB::table('log1_delivery_reservations')->where('source', $source)->where('delivery_id', $deliveryId);
    }
}
