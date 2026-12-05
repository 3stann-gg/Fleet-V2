@extends('layouts.app')

@section('title', 'Clinical 1 Patient Transport | HIMS Fleet')

@section('content')
    <section class="page-wrapper fleet-module-workspace" data-fleet-module="reservations">
        <div class="vehicle-page reservation-page">
            <div class="page-header">
                <div>
                    <h1>Clinical 1 Patient Transport</h1>
                    <p>Review transport requests and follow the existing manual dispatch and emergency escalation procedures.</p>
                </div>
                @isset($receipt)
                    <a href="{{ route('reservation.clinical1-transport.index', absolute: false) }}" class="btn-outline text-decoration-none">
                        <i class="ph ph-arrow-left" aria-hidden="true"></i> Back to Requests
                    </a>
                @endisset
            </div>

            @isset($receipt)
                <div class="card p-3">
                    <h2 class="h5">Request details</h2>
                    <dl class="row mb-0">
                        <dt class="col-sm-4">External request UUID</dt>
                        <dd class="col-sm-8 text-break">{{ $receipt->external_id }}</dd>
                        <dt class="col-sm-4">Request reference</dt>
                        <dd class="col-sm-8 text-break">{{ $receipt->request_ref }}</dd>
                        <dt class="col-sm-4">Provider priority</dt>
                        <dd class="col-sm-8">{{ $receipt->priority }}</dd>
                        <dt class="col-sm-4">Pickup zone</dt>
                        <dd class="col-sm-8">
                            {{ $receipt->pickup_zone }}
                            @if($assessment['pickup'])
                                <div>{{ $assessment['pickup']->name }} · {{ $assessment['pickup']->address }}</div>
                            @endif
                        </dd>
                        <dt class="col-sm-4">Destination zone</dt>
                        <dd class="col-sm-8">
                            {{ $receipt->destination_zone }}
                            @if($assessment['destination'])
                                <div>{{ $assessment['destination']->name }} · {{ $assessment['destination']->address }}</div>
                            @endif
                        </dd>
                        <dt class="col-sm-4">Passenger count</dt>
                        <dd class="col-sm-8">{{ $receipt->passenger_count }}</dd>
                        <dt class="col-sm-4">Transport requirements</dt>
                        <dd class="col-sm-8">
                            @forelse($receipt->needs as $need => $required)
                                <div>{{ str($need)->headline() }}: {{ $required ? 'Reported required' : 'Reported as not required' }}</div>
                            @empty
                                No requirements reported
                            @endforelse
                        </dd>
                        <dt class="col-sm-4">Integration receipt status</dt>
                        <dd class="col-sm-8">{{ $receipt->status }}</dd>
                        <dt class="col-sm-4">Received</dt>
                        <dd class="col-sm-8">
                            <time datetime="{{ $receipt->created_at->toIso8601String() }}">{{ $receipt->created_at->format('M j, Y g:i A T') }}</time>
                        </dd>
                        <dt class="col-sm-4">Operational eligibility</dt>
                        <dd class="col-sm-8">
                            {{ $linkedReservation ? 'Linked to Fleet' : ($canCreate ? 'Ready for Fleet scheduling review' : 'Scheduling blocked') }}
                            @if($assessment['vehicle_verified'])
                                <div>A vehicle matches the recorded seating and capability requirements. Confirm availability and assignment separately.</div>
                            @endif
                        </dd>
                        @if($assessment['blockers'] !== [])
                            <dt class="col-sm-4">Scheduling blockers</dt>
                            <dd class="col-sm-8">
                                <ul class="ps-3 mb-0">
                                    @foreach($assessment['blockers'] as $blocker)
                                        <li>{{ $blocker }}</li>
                                    @endforeach
                                </ul>
                            </dd>
                        @endif
                        @if($linkedReservationNumber !== null)
                            <dt class="col-sm-4">Linked Fleet reservation</dt>
                            <dd class="col-sm-8">
                                {{ $linkedReservationNumber }}
                                <a class="btn-outline btn-sm ms-2"
                                   href="{{ route('reservation.index', ['view_reservation' => $linkedReservation->id], absolute: false) }}">View Linked Reservation</a>
                            </dd>
                            <dt class="col-sm-4">Fleet reservation status</dt>
                            <dd class="col-sm-8">{{ $linkedReservation->status }}</dd>
                            @if($fleetTripStatus)
                                <dt class="col-sm-4">Fleet trip status</dt>
                                <dd class="col-sm-8">{{ $fleetTripStatus }}</dd>
                            @endif
                        @endif
                        @if($receipt->pickup_arrived_at || $receipt->boarded_at)
                            <dt class="col-sm-4">Pickup arrival</dt>
                            <dd class="col-sm-8">{{ $receipt->pickup_arrived_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                            <dt class="col-sm-4">Boarding</dt>
                            <dd class="col-sm-8">{{ $receipt->boarded_at?->format('M j, Y H:i T') ?? 'Awaiting confirmation' }}</dd>
                        @endif
                        @if($milestonesDispatch)
                            <dt class="col-sm-4">Dispatch milestones</dt>
                            <dd class="col-sm-8"><a href="{{ route('dispatch.clinical1.show', $milestonesDispatch, absolute: false) }}">Open pickup and boarding</a></dd>
                        @endif
                        <dt class="col-sm-4">Cancellation review</dt>
                        <dd class="col-sm-8">
                            {{ $receipt->cancelled_at ? 'Cancelled' : ($receipt->boarded_at ? 'Unavailable after boarding' : ($receipt->cancellation_requested_at ? 'Pending driver-confirmed stop' : $cancellationReview)) }}
                        </dd>
                    </dl>
                </div>
                @if(session('status'))
                    <p class="alert alert-success mt-3" role="status">{{ session('status') }}</p>
                @endif
                @if($errors->any())
                    <ul class="alert alert-danger mt-3 ps-4" role="alert">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif
                @if($canCreate)
                    <form class="card p-3 mt-3" method="POST"
                          action="{{ route('reservation.clinical1-transport.reservation.store', $receipt->external_id, absolute: false) }}">
                        @csrf
                        <h2 class="h5">Create Reservation</h2>
                        <p>Confirm the schedule and priority. Fleet creates a pending reservation without assigning a vehicle or driver.</p>
                        <div class="row g-3 mb-3">
                            <div class="col-md">
                                <label for="clinical1-schedule-date" class="form-label">Schedule date</label>
                                <input id="clinical1-schedule-date" type="date" name="schedule_date" value="{{ old('schedule_date') }}" class="form-control" required>
                            </div>
                            <div class="col-md">
                                <label for="clinical1-schedule-time" class="form-label">Schedule time ({{ config('app.timezone') }})</label>
                                <input id="clinical1-schedule-time" type="time" name="schedule_time" value="{{ old('schedule_time') }}" class="form-control" required>
                            </div>
                            <div class="col-md">
                                <label for="clinical1-priority" class="form-label">Fleet priority</label>
                                <select id="clinical1-priority" name="priority" class="form-select" required>
                                    <option value="">Choose priority</option>
                                    @foreach(['urgent' => 'Urgent', 'routine' => 'Routine', 'scheduled' => 'Scheduled'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('priority', strtolower($receipt->priority)) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div><button class="btn-primary" type="submit">Create Reservation</button></div>
                    </form>
                @endif
            @else
                <div class="card">
                    <div class="table-responsive">
                        <table class="fleet-table" aria-label="Clinical 1 transport receipts">
                            <thead>
                                <tr>
                                    <th scope="col">Request reference and UUID</th>
                                    <th scope="col">Priority</th>
                                    <th scope="col">Pickup and destination</th>
                                    <th scope="col">Passengers</th>
                                    <th scope="col">Requirements</th>
                                    <th scope="col">Receipt status</th>
                                    <th scope="col">Fleet reservation</th>
                                    <th scope="col">Received</th>
                                    <th scope="col">Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($receipts as $item)
                                    <tr>
                                        <td class="text-break">
                                            {{ $item->request_ref }}
                                            <div class="small text-muted">{{ $item->external_id }}</div>
                                        </td>
                                        <td>{{ $item->priority }}</td>
                                        <td>{{ $item->pickup_zone }} &rarr; {{ $item->destination_zone }}</td>
                                        <td>{{ $item->passenger_count }}</td>
                                        <td>
                                            @forelse(array_keys(array_filter($item->needs)) as $need)
                                                <div>{{ str($need)->headline() }}</div>
                                            @empty
                                                None reported
                                            @endforelse
                                        </td>
                                        <td>{{ $item->status }}</td>
                                        <td>
                                            @if($linkedReservations[$item->id])
                                                {{ $linkedReservations[$item->id]->reservation_number }}
                                                <div>{{ $linkedReservations[$item->id]->status }}</div>
                                            @else
                                                Review details
                                            @endif
                                        </td>
                                        <td><time datetime="{{ $item->created_at->toIso8601String() }}">{{ $item->created_at->format('M j, Y g:i A T') }}</time></td>
                                        <td>
                                            <a href="{{ route('reservation.clinical1-transport.show', ['externalId' => $item->external_id], absolute: false) }}"
                                               class="btn-outline btn-sm text-nowrap text-decoration-none">View Details</a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="9">No Clinic 1 transport requests received.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if($receipts->hasPages())
                        <div class="p-3">{{ $receipts->links() }}</div>
                    @endif
                </div>
            @endisset
        </div>
    </section>
@endsection
