<?php

namespace App\Http\Controllers\Clinical1;

use App\Http\Controllers\Controller;
use App\Models\Clinical1\DispatchReceipt;
use App\Services\Clinical1\ReservationMapping;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class TransportPreviewController extends Controller
{
    public function index(): Response
    {
        $this->requirePreview();

        return $this->preview(['receipts' => DispatchReceipt::query()->latest('id')->paginate(25)]);
    }

    public function show(string $externalId, ReservationMapping $mapping): Response
    {
        $this->requirePreview();

        $receipt = DispatchReceipt::query()->where('external_id', $externalId)->first();
        abort_if($receipt === null, 404);

        $assessment = $mapping->assess($receipt);
        $linked = $assessment['linked_reservation'];
        $linkedReservationNumber = $linked !== null && Gate::allows('view', $linked)
            ? $linked->reservation_number
            : null;

        return $this->preview([
            'receipt' => $receipt,
            'assessment' => $assessment,
            'linkedReservationNumber' => $linkedReservationNumber,
        ]);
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
