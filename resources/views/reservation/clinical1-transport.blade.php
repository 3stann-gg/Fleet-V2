@extends('layouts.app')

@section('title', 'Clinical 1 Patient Transport | HIMS Fleet')

@section('content')
    <section class="page-wrapper fleet-module-workspace" data-fleet-module="reservations">
        <div class="vehicle-page reservation-page">
            <div class="page-header">
                <div>
                    <h1>Clinical 1 Patient Transport</h1>
                    <p>Read-only receipts. Follow the existing manual dispatch and emergency escalation procedures.</p>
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
                            {{ $assessment['blockers'] === [] ? 'Ready for manual review' : 'Scheduling blocked' }}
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
                            <dd class="col-sm-8">{{ $linkedReservationNumber }}</dd>
                        @endif
                    </dl>
                </div>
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
                                    <th scope="col">Receipt status</th>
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
                                        <td>{{ $item->status }}</td>
                                        <td><time datetime="{{ $item->created_at->toIso8601String() }}">{{ $item->created_at->format('M j, Y g:i A T') }}</time></td>
                                        <td>
                                            <a href="{{ route('reservation.clinical1-transport.show', ['externalId' => $item->external_id], absolute: false) }}"
                                               class="btn-outline btn-sm text-nowrap text-decoration-none">View Details</a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="7">No Clinic 1 transport requests received.</td></tr>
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
