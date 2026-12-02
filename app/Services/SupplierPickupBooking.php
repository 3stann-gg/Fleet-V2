<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class SupplierPickupBooking
{
    public function __construct(private readonly ReservationNumberAllocator $numbers) {}

    public function enabled(): bool
    {
        return config('services.log2.supplier_pickups.enabled') === true
            && config('services.log2.supplier_pickups.booking_enabled') === true
            && Schema::hasTable('supplier_pickup_reservations') && $this->numbers->storageReady()
            && Log1HttpClient::supplierHostConfigured();
    }

    public function destination(array $pickup): ?string
    {
        $facility = $pickup['destination']['facility'];
        $destinations = config('services.log2.supplier_pickups.destinations');
        $address = is_array($destinations) && $facility !== null ? ($destinations[$facility] ?? null) : null;

        return is_string($address) && trim($address) !== '' && mb_strlen(trim($address)) <= 255 ? trim($address) : null;
    }

    public function blockers(array $pickup): array
    {
        $blockers = $pickup['scheduling_blockers'];
        if ($this->destination($pickup) === null) {
            $blockers[] = 'An approved receiving address is required for this facility.';
        }
        if (collect([$pickup['supplier']['pickup_address'], $pickup['supplier']['pickup_location'], $pickup['destination']['facility']])
            ->contains(fn ($text) => mb_strlen($text ?? '') > 255)) {
            $blockers[] = 'A pickup or receiving location is too long.';
        }

        return $blockers;
    }

    public function reviewToken(array $pickup): string
    {
        return hash_hmac('sha256', json_encode([
            'supplier-pickup-v1', $pickup['asn_number'], $pickup['delivery_id'], $pickup['purchase_order_number'],
            $pickup['supplier']['pickup_address'], $pickup['supplier']['pickup_location'], $pickup['status'],
            $pickup['destination']['facility'], $this->destination($pickup), $pickup['expected_arrival_date'],
            $pickup['is_cold_chain'], $pickup['items'],
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function existing(string $asn): ?object
    {
        if (! Schema::hasTable('supplier_pickup_reservations')) {
            return null;
        }

        return DB::table('supplier_pickup_reservations')->useWritePdo()->where('asn_key', hash('sha256', $asn))
            ->whereNotNull('reservation_id')->first();
    }

    public function book(array $pickup, array $input, string $intent, User $dispatcher): ?int
    {
        return DB::transaction(function () use ($pickup, $input, $intent, $dispatcher): ?int {
            $asnKey = hash('sha256', $pickup['asn_number']);
            $deliveryKey = hash('sha256', $pickup['delivery_id']);
            // The two unique keys serialize competing claims for either provider identifier.
            $links = DB::table('supplier_pickup_reservations');
            $links->insertOrIgnore([
                'asn_key' => $asnKey, 'delivery_key' => $deliveryKey, 'asn_number' => $pickup['asn_number'],
                'delivery_id' => $pickup['delivery_id'], 'intent_digest' => $intent,
                'pickup_point' => $pickup['supplier']['pickup_location'], 'receiving_facility' => $pickup['destination']['facility'],
            ]);
            $link = $links->where('asn_key', $asnKey)->lockForUpdate()->first();
            if ($link === null || $link->delivery_key !== $deliveryKey || ! hash_equals($link->intent_digest, $intent)) {
                return null;
            }
            if ($link->reservation_id !== null) {
                return (int) $link->reservation_id;
            }

            $reservation = Reservation::create([
                'reservation_number' => $this->numbers->allocate(), 'request_type' => Reservation::SUPPLIER_PICKUP,
                'requested_by' => $dispatcher->id, 'department' => 'Logistics',
                'pickup_location' => $pickup['supplier']['pickup_address'], 'destination' => $this->destination($pickup),
                'schedule_date' => $input['schedule_date'], 'schedule_time' => $input['schedule_time'],
                'priority' => $input['priority'], 'status' => 'Pending',
            ]);
            $links->update(['reservation_id' => $reservation->id]);
            AuditLogService::log('Reservation Management', 'Created',
                "Created supplier pickup reservation {$reservation->reservation_number}.", $reservation);

            return $reservation->id;
        }, 3);
    }

    public static function instructions(Reservation $reservation): ?object
    {
        return Schema::hasTable('supplier_pickup_reservations')
            ? DB::table('supplier_pickup_reservations')->where('reservation_id', $reservation->id)->first(['pickup_point', 'receiving_facility'])
            : null;
    }

    public static function assertRouteReady(?Reservation $reservation, ?RoutePlan $route): void
    {
        if (! $reservation?->isSupplierPickup()) {
            return;
        }
        if ($route?->status !== 'Ready For Dispatch' || $route->origin !== $reservation->pickup_location
            || $route->destination !== $reservation->destination || (float) $route->estimated_distance <= 0
            || (int) $route->estimated_time <= 0 || ! Schema::hasTable('supplier_pickup_reservations')
            || ! DB::table('supplier_pickup_reservations')->where('reservation_id', $reservation->id)->exists()) {
            throw ValidationException::withMessages(['route' => 'Supplier pickups require a linked, Ready For Dispatch route with the booked pickup and receiving addresses and a positive route estimate.']);
        }
    }
}
