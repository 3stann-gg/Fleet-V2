<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\TripLog;
use App\Support\Log1IntegrationResponse;
use App\Support\Log1ShipmentId;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class IntegrationTransportStatusController extends Controller
{
    public function __invoke(Request $request, string $shipmentId): JsonResponse
    {
        if (! Log1ShipmentId::isValid($shipmentId)) {
            return Log1IntegrationResponse::error($request, 400, 'INVALID_REQUEST', 'Invalid shipment ID.');
        }

        $links = config('services.log1.inbound.shipment_links');
        $reservationId = is_array($links) && ! array_is_list($links) ? ($links[$shipmentId] ?? null) : null;
        if (! Log1ShipmentId::isValid($reservationId)) {
            return $this->notFound($request);
        }

        $dispatches = Dispatch::query()
            ->select(['id', 'reservation_id', 'dispatch_number', 'trip_status'])
            ->whereNull('archived_at');

        $tripLogs = TripLog::query()
            ->select(['dispatch_id', 'submitted_at'])
            ->selectRaw('CASE WHEN LENGTH(TRIM(delivery_proof_photo)) > 0 THEN 1 ELSE 0 END AS proof_recorded');

        $bookings = Reservation::query()
            ->leftJoinSub($dispatches, 'active_dispatch', 'active_dispatch.reservation_id', '=', 'reservations.id')
            ->leftJoinSub($tripLogs, 'dispatch_proof', 'dispatch_proof.dispatch_id', '=', 'active_dispatch.id')
            ->where('reservations.shipment_id', $shipmentId)
            ->whereIn('reservations.request_type', ['medical_supply_delivery', 'Supply Delivery'])
            ->select([
                'reservations.id', 'reservations.reservation_number', 'reservations.request_type', 'reservations.status',
                'reservations.archived_at', 'reservations.schedule_date', 'reservations.schedule_time',
                'active_dispatch.dispatch_number', 'active_dispatch.trip_status',
                'dispatch_proof.proof_recorded', 'dispatch_proof.submitted_at as proof_recorded_at',
            ])
            ->withCasts(['proof_recorded_at' => 'datetime'])
            ->useWritePdo()
            ->orderByRaw('CASE WHEN reservations.id = ? THEN 0 ELSE 1 END', [$reservationId])
            ->limit(2)
            ->get();

        $booking = $bookings->first();
        if ($booking === null || (string) $booking->getKey() !== $reservationId || ! $booking->isSupplyDelivery()) {
            return $this->notFound($request);
        }

        $transportStatus = $this->transportStatus($booking);
        if ($bookings->count() !== 1 || $transportStatus === null) {
            return Log1IntegrationResponse::error($request, 409, 'TRANSPORT_LINK_CONFLICT', 'Fleet cannot resolve a unique transport status.');
        }

        $proofStatus = match (true) {
            $transportStatus !== 'completed' => 'not_yet_due',
            (bool) $booking->proof_recorded => 'recorded',
            default => 'pending',
        };

        return response()->json([
            'data' => [
                'shipment_id' => $shipmentId,
                'reservation_number' => $booking->reservation_number,
                'dispatch_number' => $booking->dispatch_number,
                'transport_status' => $transportStatus,
                'is_archived' => $booking->archived_at !== null,
                'requested_pickup_at' => $this->requestedPickupAt($booking),
                'delivery_proof_status' => $proofStatus,
                'proof_recorded_at' => $proofStatus === 'recorded' ? $booking->proof_recorded_at?->format(DATE_ATOM) : null,
                'as_of' => now()->format(DATE_ATOM),
            ],
        ]);
    }

    private function transportStatus(Reservation $booking): ?string
    {
        return match ([$booking->status, $booking->trip_status]) {
            ['Pending', null] => 'pending_approval',
            ['Approved', null] => 'approved',
            ['Rejected', null] => 'rejected',
            ['Approved', 'Pending'] => 'awaiting_driver',
            ['Scheduled', 'Assigned'] => 'assigned',
            ['Scheduled', 'En Route'] => 'en_route',
            ['Scheduled', 'Arrived'] => 'arrived',
            ['Completed', 'Completed'] => 'completed',
            ['Cancelled', null], ['Cancelled', 'Cancelled'] => 'cancelled',
            default => null,
        };
    }

    private function requestedPickupAt(Reservation $booking): ?string
    {
        $date = $booking->getRawOriginal('schedule_date');
        $time = $booking->schedule_time;
        if (! is_string($date) || ! preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})(?: 00:00:00)?\z/', $date, $dateParts)
            || ! is_string($time) || ! preg_match('/\A[0-9]{2}:[0-9]{2}(?::[0-9]{2})?\z/', $time)
        ) {
            return null;
        }

        $format = strlen($time) === 5 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
        $localPickup = $dateParts[1].' '.$time;
        $pickupAt = DateTimeImmutable::createFromFormat('!'.$format, $localPickup, new DateTimeZone(config('app.timezone')));

        return $pickupAt !== false && $pickupAt->format($format) === $localPickup
            ? $pickupAt->format(DATE_ATOM)
            : null;
    }

    private function notFound(Request $request): JsonResponse
    {
        return Log1IntegrationResponse::error($request, 404, 'TRANSPORT_NOT_FOUND', 'Transport status is unavailable.');
    }
}
