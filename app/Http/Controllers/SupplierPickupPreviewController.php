<?php

namespace App\Http\Controllers;

use App\Exceptions\Log1ApiException;
use App\Models\Reservation;
use App\Services\Log1HttpClient;
use App\Services\ReservationSettings;
use App\Services\SupplierPickupBooking;
use App\Services\SupplierPickupClient;
use App\Services\SupplierPickupPoller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class SupplierPickupPreviewController extends Controller
{
    public function __construct(private readonly SupplierPickupPoller $poller) {}

    public function __invoke(Request $request, SupplierPickupClient $client): Response
    {
        if (config('services.log2.supplier_pickups.enabled') !== true) {
            return $this->preview(['message' => 'The supplier pickup preview is disabled.'], 503);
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
            $page = $client->listPickups((int) ($query['page'] ?? 1), (int) ($query['per_page'] ?? 25));
        } catch (Log1ApiException $exception) {
            return $this->upstreamError($exception);
        }

        $paginator = new LengthAwarePaginator($page['data'], $page['total'], $page['per_page'], $page['current_page'], [
            'path' => route('reservation.supplier-pickups.index', absolute: false),
            'query' => ['per_page' => $page['per_page']],
        ]);

        return $this->preview(['paginator' => $paginator]);
    }

    public function show(string $asn, SupplierPickupClient $client, SupplierPickupBooking $booking): Response
    {
        if (config('services.log2.supplier_pickups.enabled') !== true) {
            return $this->preview(['message' => 'The supplier pickup preview is disabled.', 'detail' => true], 503);
        }

        $linked = Log1HttpClient::validSupplierAsn($asn) ? $booking->existing($asn) : null;
        try {
            $pickup = $client->getPickup($asn);
        } catch (InvalidArgumentException) {
            return $this->preview(['message' => 'The requested supplier ASN could not be found.', 'detail' => true], 404);
        } catch (Log1ApiException $exception) {
            return $this->upstreamError($exception, detail: true, linked: $linked);
        }

        $blockers = $booking->blockers($pickup);
        $canBook = $booking->enabled() && $linked === null && $blockers === [] && $this->mayBook();

        return $this->preview(['pickups' => [$pickup], 'detail' => true, 'linked' => $linked,
            'bookingBlockers' => $blockers, 'receivingAddress' => $booking->destination($pickup),
            'reviewToken' => $canBook ? $booking->reviewToken($pickup) : null]);
    }

    public function book(Request $request, string $asn, SupplierPickupClient $client, SupplierPickupBooking $booking, ReservationSettings $settings): RedirectResponse|Response
    {
        abort_unless($this->mayBook(), 403);
        abort_unless(Log1HttpClient::validSupplierAsn($asn), 404);
        abort_unless($booking->enabled(), 503, 'Supplier pickup booking is unavailable.');
        $input = $request->validate([
            'review_token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'schedule_time' => ['required', 'date_format:H:i'],
            'priority' => ['required', 'in:routine,urgent,scheduled'],
        ]);
        $intent = hash('sha256', implode('|', [$input['review_token'], $input['schedule_date'], $input['schedule_time'], $input['priority']]));
        $existing = $booking->existing($asn);
        if ($existing !== null) {
            abort_unless(hash_equals($existing->intent_digest, $intent), 409, 'This supplier pickup already has a reservation.');

            return $this->reservationRedirect((int) $existing->reservation_id);
        }
        $range = $settings->scheduleDateRange($settings->current());
        $request->validate(['schedule_date' => ['after_or_equal:'.$range['minimum'], 'before_or_equal:'.$range['maximum']]]);
        try {
            $pickup = $client->getPickup($asn);
        } catch (Log1ApiException $exception) {
            return $this->upstreamError($exception, detail: true);
        }
        abort_unless($booking->blockers($pickup) === [] && hash_equals($booking->reviewToken($pickup), $input['review_token']),
            409, 'Review the supplier pickup again. Its details or eligibility changed.');
        $request->validate(['schedule_date' => ['before_or_equal:'.$pickup['expected_arrival_date']]]);
        if (now()->format('Y-m-d H:i') >= $input['schedule_date'].' '.$input['schedule_time']) {
            throw ValidationException::withMessages(['schedule_time' => 'Choose a future pickup time.']);
        }
        try {
            $id = $booking->book($pickup, $input, $intent, $request->user());
        } catch (Throwable $exception) {
            Log::error('Supplier pickup reservation transaction failed.', ['exception_type' => $exception::class]);
            abort(503, 'Fleet could not save this supplier pickup reservation.');
        }
        abort_if($id === null, 409, 'This supplier pickup already has a conflicting reservation.');

        return $this->reservationRedirect($id);
    }

    private function reservationRedirect(int $id): RedirectResponse
    {
        Gate::authorize('view', Reservation::findOrFail($id));

        return redirect()->route('reservation.index', ['view_reservation' => $id], 303);
    }

    private function mayBook(): bool
    {
        return request()->user()->hasRole('dispatcher') && Gate::allows('reservations.supplier_pickups.book')
            && Gate::allows('create', Reservation::class);
    }

    private function upstreamError(Log1ApiException $exception, bool $detail = false, ?object $linked = null): Response
    {
        if ($detail && $exception->errorCode === 'LOG1_API_NOT_FOUND') {
            return $this->preview(['message' => 'The requested supplier ASN could not be found.', 'detail' => true, 'linked' => $linked], 404);
        }

        $message = match ($exception->errorCode) {
            'SUPPLIER_PICKUP_API_INVALID_RESPONSE', 'LOG1_API_INVALID_RESPONSE' => 'HIMS returned incomplete or invalid supplier pickup information.',
            'LOG1_API_RATE_LIMITED' => 'HIMS is limiting supplier pickup requests. Try again later.',
            default => 'Supplier pickups are temporarily unavailable. Try again later.',
        };

        return $this->preview(['message' => $message, 'detail' => $detail, 'linked' => $linked], 502);
    }

    /** @param array{message?: string, paginator?: LengthAwarePaginator, pickups?: list<array<string, mixed>>, detail?: bool} $data */
    private function preview(array $data, int $status = 200): Response
    {
        return response()->view('reservation.supplier-pickups', $data + ['pollStatus' => $this->poller->status()], $status,
            ['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'private, no-store']);
    }
}
