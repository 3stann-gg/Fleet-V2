<?php

namespace App\Http\Controllers\Clinical1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical1\CreateDispatchRequest;
use App\Services\Clinical1\ReceiveDispatchRequest;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DispatchRequestController extends Controller
{
    public function store(CreateDispatchRequest $request, ReceiveDispatchRequest $receiver): JsonResponse
    {
        try {
            [$receipt, $created] = $receiver->receive($request->receiptPayload(), $request->validated('idempotency_key'));
        } catch (ConflictHttpException $failure) {
            return response()->json(['message' => $failure->getMessage()], 409);
        } catch (QueryException $failure) {
            Log::error('Clinic 1 dispatch receipt could not be stored.', ['exception_type' => $failure::class]);

            return response()->json(['message' => 'Integration is temporarily unavailable.'], 503);
        }

        return response()->json(['external_id' => $receipt->external_id, 'status' => $receipt->status], $created ? 201 : 200);
    }

    public function cancel(): JsonResponse
    {
        return response()->json(['message' => 'Clinic 1 cancellation processing is blocked. Follow the agreed manual procedure.'], 409);
    }
}
