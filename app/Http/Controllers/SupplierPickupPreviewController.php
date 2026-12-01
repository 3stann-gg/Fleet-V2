<?php

namespace App\Http\Controllers;

use App\Exceptions\Log1ApiException;
use App\Services\SupplierPickupClient;
use App\Services\SupplierPickupPoller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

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

    public function show(string $asn, SupplierPickupClient $client): Response
    {
        if (config('services.log2.supplier_pickups.enabled') !== true) {
            return $this->preview(['message' => 'The supplier pickup preview is disabled.', 'detail' => true], 503);
        }

        try {
            $pickup = $client->getPickup($asn);
        } catch (InvalidArgumentException) {
            return $this->preview(['message' => 'The requested supplier ASN could not be found.', 'detail' => true], 404);
        } catch (Log1ApiException $exception) {
            return $this->upstreamError($exception, detail: true);
        }

        return $this->preview(['pickups' => [$pickup], 'detail' => true]);
    }

    private function upstreamError(Log1ApiException $exception, bool $detail = false): Response
    {
        if ($detail && $exception->errorCode === 'LOG1_API_NOT_FOUND') {
            return $this->preview(['message' => 'The requested supplier ASN could not be found.', 'detail' => true], 404);
        }

        $message = match ($exception->errorCode) {
            'SUPPLIER_PICKUP_API_INVALID_RESPONSE', 'LOG1_API_INVALID_RESPONSE' => 'HIMS returned incomplete or invalid supplier pickup information.',
            'LOG1_API_RATE_LIMITED' => 'HIMS is limiting supplier pickup requests. Try again later.',
            default => 'Supplier pickups are temporarily unavailable. Try again later.',
        };

        return $this->preview(['message' => $message, 'detail' => $detail], 502);
    }

    /** @param array{message?: string, paginator?: LengthAwarePaginator, pickups?: list<array<string, mixed>>, detail?: bool} $data */
    private function preview(array $data, int $status = 200): Response
    {
        return response()->view('reservation.supplier-pickups', $data + ['pollStatus' => $this->poller->status()], $status, ['Referrer-Policy' => 'no-referrer']);
    }
}
