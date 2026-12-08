<?php

namespace App\Http\Controllers\Clinical1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DispatchController;
use App\Models\Dispatch;
use App\Services\Clinical1\TransportLifecycle;
use App\Services\DispatchAssignmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class TransportMilestoneController extends Controller
{
    public function show(Dispatch $dispatch): Response
    {
        Gate::authorize('view', $dispatch);
        $receipt = $dispatch->reservation?->clinical1Receipt();
        abort_unless($receipt !== null && (TransportLifecycle::milestonesEnabled() || $receipt->awaitingSafeStop()), 404);
        $canConfirm = auth()->user()?->status === 'active' && Gate::allows('update', $dispatch)
            && $dispatch->archived_at === null && $dispatch->reservation->archived_at === null && $receipt->cancelled_at === null;
        $nextMilestone = null;
        if ($canConfirm && $receipt->awaitingSafeStop() && $dispatch->trip_status === 'En Route'
            && auth()->user()->hasRole('driver') && (int) $dispatch->accepted_by === (int) auth()->id()) {
            $nextMilestone = ['safe-stop', 'Confirm safe stop'];
        } elseif ($canConfirm && ! $receipt->awaitingSafeStop() && TransportLifecycle::milestonesEnabled()) {
            $nextMilestone = match (true) {
                $dispatch->trip_status === 'Assigned' => ['pickup-departure', 'Confirm departure towards pickup'],
                $dispatch->trip_status === 'Arrived' && $receipt->destination_departed_at !== null => ['safe-delivery', 'Confirm safe patient delivery'],
                $dispatch->trip_status !== 'En Route' || $receipt->pickup_departed_at === null => null,
                $receipt->pickup_arrived_at === null => ['pickup-arrival', 'Confirm arrival at pickup'],
                $receipt->boarded_at === null => ['boarding', 'Confirm patient boarded'],
                $receipt->destination_departed_at === null => ['destination-departure', 'Confirm departure towards external destination'],
                default => ['destination-arrival', 'Confirm arrival at external destination'],
            };
        }

        return response()->view('dispatch.clinical1-transport', compact('dispatch', 'receipt', 'nextMilestone'), 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function store(
        Request $request, Dispatch $dispatch, string $milestone, TransportLifecycle $lifecycle,
        DispatchController $dispatchController, DispatchAssignmentService $assignmentService,
    ): RedirectResponse {
        $tripStatus = match ($milestone) {
            'pickup-departure' => 'En Route',
            'destination-arrival' => 'Arrived',
            'safe-delivery' => 'Completed',
            default => null,
        };
        if ($tripStatus !== null) {
            abort_unless(TransportLifecycle::milestonesEnabled() && $dispatch->reservation?->clinical1Receipt() !== null, 404);
            $request->replace(['trip_status' => $tripStatus, 'clinic1_milestone' => $milestone]);
            $response = $dispatchController->transition($request, $dispatch, $assignmentService);
            if (! $response->isSuccessful()) {
                return back()->withErrors(['milestone' => $response->getData(true)['message'] ?? 'Unable to confirm the milestone.']);
            }
        } else {
            $lifecycle->confirm($dispatch, $request->user(), $milestone);
        }

        return redirect()->route($milestone === 'safe-stop' ? 'dispatch' : 'dispatch.clinical1.show',
            $milestone === 'safe-stop' ? [] : ['dispatch' => $dispatch]);
    }
}
