<?php

namespace App\Http\Controllers\Clinical1;

use App\Exceptions\Clinical1\CancellationConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinical1\CreateDispatchRequest;
use App\Services\Clinical1\ReceiveDispatchRequest;
use App\Services\Clinical1\TransportLifecycle;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

    public function cancel(Request $request, TransportLifecycle $lifecycle, string $externalId): JsonResponse
    {
        if (config('clinical1.cancellation_enabled') !== true) {
            return response()->json([
                'code' => 'CANCELLATION_DISABLED', 'disposition' => 'BLOCKED',
                'message' => 'Clinic 1 cancellation processing is blocked. Follow the agreed manual procedure.',
            ], 409);
        }

        $body = $request->getContent();
        abort_unless($request->isJson(), 415, 'JSON is required.');
        abort_if(strlen($body) > 1024, 413, 'Cancellation request exceeds the size limit.');
        $payload = json_decode($body, true, 4);
        abort_unless(is_array($payload) && array_diff(array_keys($payload), ['request_ref', 'reason_code']) === []
            && is_string($payload['request_ref'] ?? null) && mb_strlen($payload['request_ref']) <= 191 && trim($payload['request_ref']) !== ''
            && preg_match('/\A[^\p{Cc}]+\z/u', $payload['request_ref']) === 1
            && (! array_key_exists('reason_code', $payload) || in_array($payload['reason_code'], TransportLifecycle::CANCELLATION_REASONS, true)),
            422, 'Invalid Clinic 1 cancellation request.');
        try {
            $ack = $lifecycle->cancel($externalId, $payload['request_ref'], $payload['reason_code'] ?? null);
        } catch (CancellationConflict $conflict) {
            $body = ['code' => $conflict->errorCode, 'disposition' => $conflict->disposition, 'message' => $conflict->getMessage()];
            if ($conflict->externalId !== null) {
                $body['external_id'] = $conflict->externalId;
            }

            return response()->json($body, 409);
        } catch (QueryException $failure) {
            Log::error('Clinic 1 cancellation could not be stored.', ['exception_type' => $failure::class]);

            return response()->json(['message' => 'Integration is temporarily unavailable.'], 503);
        }

        return response()->json($ack, $ack['status'] === 'CANCELLATION_PENDING' ? 202 : 200);
    }
}
