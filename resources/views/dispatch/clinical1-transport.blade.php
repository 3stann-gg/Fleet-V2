@extends('layouts.app')

@section('title', 'Clinic 1 transport milestones | HIMS Fleet')

@section('content')
    <section class="page-wrapper fleet-module-workspace" data-fleet-module="dispatch">
        <div class="vehicle-page">
            <div class="page-header">
                <div>
                    <h1>Clinic 1 transport milestones</h1>
                    <p>Dispatch {{ $dispatch->dispatch_number }}</p>
                </div>
                <a class="btn-outline" href="{{ route('dispatch', absolute: false) }}">Back to Dispatch</a>
            </div>
            <section class="card p-3">
                <dl class="row">
                    <dt class="col-sm-4">Fleet trip status</dt>
                    <dd class="col-sm-8">{{ $dispatch->trip_status }}</dd>
                    <dt class="col-sm-4">Departed towards pickup</dt>
                    <dd class="col-sm-8">{{ $receipt->pickup_departed_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                    <dt class="col-sm-4">Arrived at pickup</dt>
                    <dd class="col-sm-8">{{ $receipt->pickup_arrived_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                    <dt class="col-sm-4">Boarding</dt>
                    <dd class="col-sm-8">{{ $receipt->boarded_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                    <dt class="col-sm-4">Departed towards external destination</dt>
                    <dd class="col-sm-8">{{ $receipt->destination_departed_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                    <dt class="col-sm-4">Arrived at external destination</dt>
                    <dd class="col-sm-8">{{ $dispatch->arrived_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                    <dt class="col-sm-4">Safe patient delivery</dt>
                    <dd class="col-sm-8">{{ $receipt->safe_delivered_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                    <dt class="col-sm-4">Cancellation</dt>
                    <dd class="col-sm-8">
                        @if($receipt->cancelled_at)
                            Cancelled
                        @elseif($receipt->cancellation_requested_at)
                            Pending driver confirmation of a safe stop
                        @elseif($receipt->boarded_at || $dispatch->trip_status === 'Completed')
                            Unavailable after boarding or completion
                        @elseif(config('clinical1.cancellation_enabled') === true)
                            Before boarding only. Contact the dispatcher for assistance.
                        @else
                            Provider cancellation processing is disabled.
                        @endif
                    </dd>
                </dl>

                @error('milestone')
                    <p role="alert">{{ $message }}</p>
                @enderror

                @if($nextMilestone)
                    @if($nextMilestone[0] === 'safe-stop')
                        <p>Pull over safely and confirm only after the vehicle has stopped and the patient has not boarded.</p>
                    @endif
                    <form method="POST" action="{{ route('dispatch.clinical1.store', [$dispatch, $nextMilestone[0]]) }}">
                        @csrf
                        <button class="btn-primary" type="submit">{{ $nextMilestone[1] }}</button>
                    </form>
                @endif
            </section>
        </div>
    </section>
@endsection
