<?php

namespace App\Http\Controllers\Clinical1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical1\CreateReservationRequest;
use App\Models\Clinical1\DispatchReceipt;
use App\Models\Reservation;
use App\Services\Clinical1\CreateReservation;
use App\Services\Clinical1\ReservationMapping;
use App\Services\Clinical1\TransportLifecycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class TransportPreviewController extends Controller
{
    public function index(): Response
    {
        $this->requirePreview();

        $receipts = DispatchReceipt::query()->with('reservations')->latest('id')->paginate(25);
        $linkedReservations = $receipts->getCollection()->mapWithKeys(function (DispatchReceipt $receipt): array {
            $linked = $receipt->reservations->first();

            return [$receipt->id => $linked !== null && Gate::allows('view', $linked) ? $linked : null];
        });

        return $this->preview(compact('receipts', 'linkedReservations'));
    }

    public function show(string $externalId, ReservationMapping $mapping): Response
    {
        $this->requirePreview();

        $receipt = DispatchReceipt::query()->where('external_id', $externalId)->first();
        abort_if($receipt === null, 404);

        $assessment = $mapping->assess($receipt);
        $linked = $assessment['linked_reservation'];
        $linked = $linked !== null && Gate::allows('view', $linked) ? $linked : null;
        $canCreate = config('clinical1.reservation_creation_enabled') === true
            && auth()->user()?->status === 'active' && Gate::allows('create', Reservation::class)
            && array_diff(array_keys($assessment['blockers']), ['schedule', 'reservation_priority']) === [];

        return $this->preview([
            'receipt' => $receipt,
            'assessment' => $assessment,
            'linkedReservationNumber' => $linked?->reservation_number,
            'linkedReservation' => $linked,
            'fleetTripStatus' => $linked?->dispatch?->trip_status,
            'milestonesDispatch' => (TransportLifecycle::milestonesEnabled() || $receipt->awaitingSafeStop()) && $linked?->dispatch && Gate::allows('view', $linked->dispatch)
                ? $linked->dispatch : null,
            'cancellationReview' => match ($linked?->dispatch?->trip_status) {
                'Completed' => 'Retain the completed trip and reconcile the provider record manually.',
                'En Route', 'Arrived' => 'Escalate to the Fleet dispatcher. Do not interrupt an active trip through the integration.',
                'Assigned', 'Pending' => 'The Fleet dispatcher must review the dispatch and release of any assigned resources.',
                default => match ($linked?->status) {
                    'Completed' => 'Retain the completed reservation and reconcile the provider record manually.',
                    'Approved', 'Scheduled' => 'The Fleet dispatcher must review the approved reservation and assignment.',
                    'Pending' => $linked->driver_id === null
                        ? 'Review the pending reservation with Fleet personnel.'
                        : 'Review the pending reservation and its vehicle and driver assignment with Fleet personnel.',
                    default => 'Review the request with authorized Fleet personnel.',
                },
            },
            'canCreate' => $canCreate,
        ]);
    }

    public function store(string $externalId, CreateReservationRequest $request, CreateReservation $reservation): RedirectResponse
    {
        $proposal = $request->validated();
        request()->replace($proposal);
        $reservation->create($externalId, $request->user(), $proposal);

        return redirect()->route('reservation.clinical1-transport.show', $externalId)
            ->with('status', 'Reservation created. Assign and approve it in Fleet.');
    }

    private function requirePreview(): void
    {
        abort_unless(config('clinical1.enabled') === true && config('clinical1.preview_enabled') === true, 404);
    }

    private function preview(array $data): Response
    {
        return response()->view('reservation.clinical1-transport', $data, 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
