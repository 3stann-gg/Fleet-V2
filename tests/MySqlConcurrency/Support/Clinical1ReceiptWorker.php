<?php

namespace Tests\MySqlConcurrency\Support;

use App\Exceptions\Clinical1\CancellationConflict;
use App\Http\Controllers\DispatchController;
use App\Http\Controllers\ReservationController;
use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Clinical1\CreateReservation;
use App\Services\Clinical1\ReceiveDispatchRequest;
use App\Services\Clinical1\StatusOutbox;
use App\Services\Clinical1\StatusWebhookClient;
use App\Services\Clinical1\TransportLifecycle;
use App\Services\DispatchAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
            if ($input['action'] === 'cancel-in-flight') {
                DatabaseBarrier::arriveAndWait($input['barrier'].'-claimed', $input['participant'], 2);
                try {
                    app(TransportLifecycle::class)->cancel($input['external_id'], $input['reference'], $input['reason']);

                    return ['connection_id' => $connectionId, 'status' => 200];
                } finally {
                    DatabaseBarrier::arriveAndWait($input['barrier'].'-release', $input['participant'], 2);
                }
            }
            if ($input['action'] === 'claim') {
                Http::preventStrayRequests();
                Http::fake(['https://clinic.example.invalid/api/v1/integrations/vrds/webhooks/dispatch-status' => function () use ($input) {
                    DatabaseBarrier::arriveAndWait($input['barrier'].'-claimed', $input['participant'], 2);
                    DatabaseBarrier::arriveAndWait($input['barrier'].'-release', $input['participant'], 2);

                    return Http::response(['success' => true, 'data' => ['status' => 'DISPATCHED'], 'request_id' => 'synthetic-race']);
                }]);
                $delivered = app(StatusOutbox::class)->deliverNext(app(StatusWebhookClient::class));

                return ['connection_id' => $connectionId, 'status' => $delivered ? 200 : 204];
            }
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
            if (in_array($input['action'], ['pickup-arrival', 'boarding', 'destination-departure'], true)) {
                app(TransportLifecycle::class)->confirm(Dispatch::findOrFail($input['dispatch_id']), User::findOrFail($input['reviewer_id']), $input['action']);

                return ['connection_id' => $connectionId, 'status' => 200];
            }
            if (in_array($input['action'], ['approve', 'pickup-departure', 'safe-delivery', 'generic-completion'], true)) {
                $actor = User::findOrFail($input['reviewer_id']);
                Auth::setUser($actor);
                $data = match ($input['action']) {
                    'pickup-departure' => ['trip_status' => 'En Route', 'clinic1_milestone' => 'pickup-departure'],
                    'safe-delivery' => ['trip_status' => 'Completed', 'clinic1_milestone' => 'safe-delivery'],
                    'generic-completion' => ['trip_status' => 'Completed'],
                    default => [],
                };
                $request = Request::create('/synthetic-concurrency-operation', 'POST', $data);
                $request->setUserResolver(fn (): User => $actor);
                $response = $input['action'] === 'approve'
                    ? app(ReservationController::class)->approve($request, Reservation::findOrFail($input['reservation_id']))
                    : app(DispatchController::class)->transition($request, Dispatch::findOrFail($input['dispatch_id']), app(DispatchAssignmentService::class));

                return ['connection_id' => $connectionId, 'status' => $response->getStatusCode()];
            }
            app(CreateReservation::class)->create($input['external_id'], User::findOrFail($input['reviewer_id']), $input['proposal']);

            return ['connection_id' => $connectionId, 'status' => 201];
        } catch (AuthorizationException $exception) {
            return ['connection_id' => $connectionId, 'status' => $exception->status() ?? 403];
        } catch (HttpExceptionInterface $exception) {
            return ['connection_id' => $connectionId, 'status' => $exception->getStatusCode(), 'code' => $exception instanceof CancellationConflict ? $exception->errorCode : null];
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
