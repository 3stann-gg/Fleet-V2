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
                    <dt class="col-sm-4">Arrived at pickup</dt>
                    <dd class="col-sm-8">{{ $receipt->pickup_arrived_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                    <dt class="col-sm-4">Boarding</dt>
                    <dd class="col-sm-8">{{ $receipt->boarded_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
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

                @if($canConfirm && !$receipt->cancelled_at)
                    @if($receipt->cancellation_requested_at && auth()->user()->hasRole('driver'))
                        <p>Pull over safely and confirm only after the vehicle has stopped and the patient has not boarded.</p>
                        <form method="POST" action="{{ route('dispatch.clinical1.store', [$dispatch, 'safe-stop']) }}">
                            @csrf
                            <button class="btn-primary" type="submit">Confirm safe stop</button>
                        </form>
                    @elseif(!$receipt->cancellation_requested_at && !$receipt->boarded_at)
                        @php($milestone = $receipt->pickup_arrived_at ? 'boarding' : 'pickup-arrival')
                        <form method="POST" action="{{ route('dispatch.clinical1.store', [$dispatch, $milestone]) }}">
                            @csrf
                            <button class="btn-primary" type="submit">
                                {{ $milestone === 'boarding' ? 'Confirm patient boarded' : 'Confirm arrival at pickup' }}
                            </button>
                        </form>
                    @endif
                @endif
            </section>
        </div>
    </section>
@endsection
