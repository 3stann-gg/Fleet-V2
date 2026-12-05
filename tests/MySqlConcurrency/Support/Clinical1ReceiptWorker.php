<?php

namespace Tests\MySqlConcurrency\Support;

use App\Http\Controllers\Clinical1\DispatchRequestController;
use App\Models\User;
use App\Services\Clinical1\CreateReservation;
use App\Services\Clinical1\ReceiveDispatchRequest;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Clinical1ReceiptWorker
{
    public function operate(array $input): array
    {
        config($input['configuration']);
        $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        DatabaseBarrier::arriveAndWait($input['barrier'], $input['participant'], 2);

        if ($input['action'] === 'cancel') {
            return ['connection_id' => $connectionId, 'status' => app(DispatchRequestController::class)->cancel()->getStatusCode()];
        }
        try {
            app(CreateReservation::class)->create($input['external_id'], User::findOrFail($input['reviewer_id']), $input['proposal']);

            return ['connection_id' => $connectionId, 'status' => 201];
        } catch (HttpExceptionInterface $exception) {
            return ['connection_id' => $connectionId, 'status' => $exception->getStatusCode()];
        }
    }

    public function run(array $input): array
    {
        $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        DatabaseBarrier::arriveAndWait($input['barrier'], $input['participant'], 2);

        try {
            [$receipt, $created] = (new ReceiveDispatchRequest)->receive($input['receipt'], $input['key']);

            return ['connection_id' => $connectionId, 'status' => $created ? 201 : 200, 'external_id' => $receipt->external_id];
        } catch (ConflictHttpException) {
            return ['connection_id' => $connectionId, 'status' => 409, 'external_id' => null];
        }
    }
}
