<?php

namespace Tests\MySqlConcurrency\Support;

use App\Services\Clinical1\ReceiveDispatchRequest;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class Clinical1ReceiptWorker
{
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
