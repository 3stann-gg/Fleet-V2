<?php

namespace App\Http\Controllers\Clinical1;

use App\Http\Controllers\Controller;
use App\Models\Dispatch;
use App\Services\Clinical1\TransportLifecycle;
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
            && $dispatch->archived_at === null && $dispatch->trip_status === 'En Route';

        return response()->view('dispatch.clinical1-transport', compact('dispatch', 'receipt', 'canConfirm'), 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function store(Request $request, Dispatch $dispatch, string $milestone, TransportLifecycle $lifecycle): RedirectResponse
    {
        $lifecycle->confirm($dispatch, $request->user(), $milestone);

        return redirect()->route($milestone === 'safe-stop' ? 'dispatch' : 'dispatch.clinical1.show',
            $milestone === 'safe-stop' ? [] : ['dispatch' => $dispatch]);
    }
}
