<?php

namespace Tests\MySqlConcurrency\Support;

use App\Http\Controllers\ReservationController;
use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Clinical1\CreateReservation;
use App\Services\Clinical1\ReceiveDispatchRequest;
use App\Services\Clinical1\TransportLifecycle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

        try {
            if ($input['action'] === 'cancel') {
                $ack = app(TransportLifecycle::class)->cancel($input['external_id'], $input['reference'], $input['reason'] ?? null);

                return ['connection_id' => $connectionId, 'status' => $ack['status'] === 'CANCELLATION_PENDING' ? 202 : 200];
            }
            if ($input['action'] === 'assign') {
                $reviewer = User::findOrFail($input['reviewer_id']);
                Auth::setUser($reviewer);
                $request = Request::create('/reservation/'.$input['reservation_id'], 'PUT', $input['pair']);
                $request->setUserResolver(fn (): User => $reviewer);
                $response = app(ReservationController::class)->update($request, Reservation::findOrFail($input['reservation_id']));

                return ['connection_id' => $connectionId, 'status' => $response->getStatusCode()];
            }
            if ($input['action'] === 'board') {
                app(TransportLifecycle::class)->confirm(Dispatch::findOrFail($input['dispatch_id']), User::findOrFail($input['reviewer_id']), 'boarding');

                return ['connection_id' => $connectionId, 'status' => 200];
            }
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
