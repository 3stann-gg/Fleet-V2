<?php

namespace App\Http\Controllers;

use App\Exceptions\Log1ApiException;
use App\Models\Reservation;
use App\Services\Log1DeliveryBooking;
use App\Services\Log1DeliveryClient;
use App\Services\ReservationSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class Log1DeliveryPreviewController extends Controller
{
    public function index(Request $request, Log1DeliveryClient $client): Response
    {
        if (! config('services.log1.enabled')) {
            return $this->preview(['message' => 'The LOG 1 delivery preview is disabled.'], 503);
        }

        $validator = Validator::make($request->query(), [
            'page' => ['sometimes', 'required', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ]);

        if ($validator->fails()) {
            return $this->preview(['message' => 'Enter a positive page number and a page size from 1 to 100.'], 422);
        }

        $query = $validator->validated();

        try {
            $page = $client->listDeliveries((int) ($query['page'] ?? 1), (int) ($query['per_page'] ?? 25));
        } catch (Log1ApiException $exception) {
            return $this->upstreamError($exception);
        }

        $paginator = new LengthAwarePaginator($page['data'], $page['total'], $page['per_page'], $page['current_page'], [
            'path' => route('reservation.log1-deliveries.index', absolute: false),
            'query' => ['per_page' => $page['per_page']],
        ]);

        return $this->preview(['paginator' => $paginator]);
    }

    public function show(string $deliveryId, Log1DeliveryClient $client, Log1DeliveryBooking $booking): Response
    {
        if (! config('services.log1.enabled')) {
            return $this->preview(['message' => 'The LOG 1 delivery preview is disabled.'], 503);
        }

        if (! $client->validDeliveryId($deliveryId)) {
            return $this->preview(['message' => 'The requested LOG 1 delivery could not be found.'], 404);
        }

        $source = $booking->source();
        $storageReady = $source !== null && $booking->storageReady();
        $linked = $storageReady ? $booking->linkedReservation($source, $deliveryId) : null;

        try {
            $delivery = $client->getDelivery($deliveryId);
        } catch (Log1ApiException $exception) {
            return $this->upstreamError($exception, detail: true, linkedReservation: $linked);
        }

        $blockers = $booking->blockers($delivery);
        $canBook = $storageReady && $linked === null && $booking->enabled() && $blockers === []
            && request()->user()->hasRole('dispatcher')
            && Gate::allows('reservations.log1_deliveries.book')
            && Gate::allows('viewAny', Reservation::class)
            && Gate::allows('create', Reservation::class)
            && $booking->canCreate();

        return $this->preview([
            'delivery' => $delivery,
            'linkedReservation' => $linked,
            'reviewToken' => $canBook ? $booking->reviewToken($source, $delivery) : null,
            'bookingBlockers' => $blockers,
        ]);
    }

    public function book(
        Request $request,
        string $deliveryId,
        Log1DeliveryClient $client,
        Log1DeliveryBooking $booking,
        ReservationSettings $settings,
    ): JsonResponse|RedirectResponse|Response {
        abort_unless($request->user()->hasRole('dispatcher'), 403);
        Gate::authorize('viewAny', Reservation::class);
        Gate::authorize('create', Reservation::class);

        $source = $booking->source();
        if (! $booking->enabled() || $source === null || ! $booking->canCreate()) {
            return $this->bookingError($request, 'LOG 1 reservation booking is unavailable.', 503);
        }
        if (! $client->validDeliveryId($deliveryId)) {
            return $this->bookingError($request, 'The requested LOG 1 delivery could not be found.', 404);
        }

        $input = $request->validate([
            'review_token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'schedule_time' => ['required', 'date_format:H:i'],
        ]);
        $intentDigest = $booking->intentDigest($input);
        $replay = $booking->replay($source, $deliveryId, $intentDigest);
        if ($replay !== null) {
            return $this->bookingResult($request, $replay);
        }

        $reservationSettings = $settings->current();
        $range = $settings->scheduleDateRange($reservationSettings);
        $request->validate(['schedule_date' => ['after_or_equal:'.$range['minimum'], 'before_or_equal:'.$range['maximum']]]);

        try {
            $delivery = $client->getDelivery($deliveryId);
        } catch (Log1ApiException $exception) {
            if ($exception->errorCode === 'LOG1_API_NOT_FOUND') {
                return $this->bookingError($request, 'The requested LOG 1 delivery could not be found.', 404);
            }

            return $this->bookingError($request, 'Fleet could not verify this delivery with LOG 1. Try again later.', 502);
        }

        if ($booking->blockers($delivery) !== [] || ! hash_equals($booking->reviewToken($source, $delivery), $input['review_token'])) {
            return $this->bookingError($request, 'This delivery is no longer eligible or its details have changed. Review the current delivery before booking.', 409, deliveryId: $deliveryId);
        }

        try {
            $result = $booking->create($source, $delivery, $input, $intentDigest, $request->user(), $reservationSettings['requireApproval']);
        } catch (Throwable $exception) {
            Log::error('LOG 1 reservation transaction failed.', ['exception_type' => $exception::class]);

            return $this->bookingError($request, 'Fleet could not save this reservation. Try again later.', 500);
        }

        return $this->bookingResult($request, $result);
    }

    /** @param array{reservation: Reservation, created: bool, conflict: bool} $result */
    private function bookingResult(Request $request, array $result): JsonResponse|RedirectResponse|Response
    {
        $reservation = $result['reservation'];
        Gate::authorize('view', $reservation);
        $url = route('reservation.index', ['view_reservation' => $reservation->id]);

        if ($result['conflict']) {
            return $this->bookingError($request, 'This delivery already has a Fleet reservation.', 409, $reservation);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'reservation_number' => $reservation->reservation_number,
                'reservation_url' => $url,
            ], $result['created'] ? 201 : 200);
        }

        return redirect()->to($url, 303);
    }

    private function bookingError(
        Request $request,
        string $message,
        int $status,
        ?Reservation $reservation = null,
        ?string $deliveryId = null,
    ): JsonResponse|Response {
        if ($request->expectsJson()) {
            $data = ['message' => $message];
            if ($reservation !== null) {
                $data['reservation_number'] = $reservation->reservation_number;
                $data['reservation_url'] = route('reservation.index', ['view_reservation' => $reservation->id]);
            }

            return response()->json($data, $status);
        }

        return $this->preview([
            'message' => $message,
            'linkedReservation' => $reservation,
            'reviewDeliveryId' => $deliveryId,
        ], $status);
    }

    private function upstreamError(Log1ApiException $exception, bool $detail = false, ?Reservation $linkedReservation = null): Response
    {
        if ($detail && $exception->errorCode === 'LOG1_API_NOT_FOUND') {
            return $this->preview(['message' => 'The requested LOG 1 delivery could not be found.', 'linkedReservation' => $linkedReservation], 404);
        }

        $message = match ($exception->errorCode) {
            'LOG1_API_INVALID_RESPONSE', 'DELIVERY_API_INVALID_RESPONSE', 'DELIVERY_API_DUPLICATE_ID' => 'LOG 1 returned incomplete or invalid delivery information.',
            default => 'LOG 1 deliveries are temporarily unavailable. Try again later.',
        };

        return $this->preview(['message' => $message, 'linkedReservation' => $linkedReservation], 502);
    }

    /** @param array<string, mixed> $data */
    private function preview(array $data, int $status = 200): Response
    {
        return response()->view('reservation.log1-deliveries', $data, $status, ['Referrer-Policy' => 'no-referrer']);
    }
}
