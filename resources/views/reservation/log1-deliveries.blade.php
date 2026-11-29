@extends('layouts.app')

@section('title', 'LOG 1 Delivery Preview | HIMS Fleet')

@section('content')
    <section class="page-wrapper fleet-module-workspace" data-fleet-module="reservations">
        <div class="vehicle-page reservation-page">
            <div class="page-header">
                <div>
                    <h1>LOG 1 Delivery Preview</h1>
                    <p>Read-only view of issued medical supplies and their delivery requirements.</p>
                </div>
                @if(isset($delivery) || (isset($message) && config('services.log1.enabled')))
                    <a href="{{ route('reservation.log1-deliveries.index', absolute: false) }}" class="btn-outline text-decoration-none" data-log1-navigation>
                        <i class="ph ph-arrow-left" aria-hidden="true"></i> Back to Deliveries
                    </a>
                @else
                    <a href="{{ route('reservation.index') }}" class="btn-outline text-decoration-none">
                        <i class="ph ph-arrow-left" aria-hidden="true"></i> Back to reservations
                    </a>
                @endif
            </div>

            <div role="status" data-log1-loading></div>

            @isset($message)
                <div class="card p-3" role="alert">{{ $message }}</div>
                @isset($reviewDeliveryId)
                    <a href="{{ route('reservation.log1-deliveries.show', ['deliveryId' => $reviewDeliveryId]) }}"
                       class="btn-outline mt-3 text-decoration-none" data-log1-navigation>Review Delivery</a>
                @endisset
                @include('reservation.partials.log1-linked-reservation')
            @elseif(isset($delivery))
                @include('reservation.partials.log1-delivery-details', ['delivery' => $delivery])
            @else
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h2 class="h5 mb-1">Issued deliveries</h2>
                            <p class="card-subtitle">Acknowledged deliveries are removed from this list.</p>
                        </div>
                        <form method="GET" action="{{ route('reservation.log1-deliveries.index') }}" class="d-flex flex-wrap align-items-center gap-2" data-log1-page-size>
                            <label for="log1PageSize">Per page</label>
                            <input type="number" class="filter-select" id="log1PageSize" name="per_page"
                                   min="1" max="100" required value="{{ $paginator->perPage() }}">
                            <button type="submit" class="btn-outline">Apply</button>
                        </form>
                    </div>
                    <div class="table-responsive">
                        <table class="fleet-table" aria-label="Issued LOG 1 deliveries">
                            <thead>
                                <tr>
                                    <th scope="col">Delivery</th>
                                    <th scope="col">Status and dates</th>
                                    <th scope="col">Pickup and destination</th>
                                    <th scope="col">Items</th>
                                    <th scope="col">Scheduling review</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($paginator as $delivery)
                                    <tr>
                                        <td class="text-break">
                                            <strong>{{ $delivery['delivery_id'] }}</strong>
                                            <div>{{ $delivery['department'] }}</div>
                                            <div>Delivery method: {{ $delivery['delivery_method'] ?? 'Not provided' }}</div>
                                            <div>Urgency: {{ str($delivery['urgency'])->headline() }}</div>
                                            <a href="{{ route('reservation.log1-deliveries.show', ['deliveryId' => $delivery['delivery_id']], absolute: false) }}"
                                               class="btn-outline btn-sm mt-2 text-nowrap text-decoration-none"
                                               aria-label="View Details for {{ $delivery['delivery_id'] }}"
                                               data-log1-navigation>
                                                View Details
                                            </a>
                                        </td>
                                        <td class="text-break">
                                            <div>Delivery: {{ str($delivery['status'])->headline() }}</div>
                                            <div>Supply: {{ str($delivery['supply_status'])->headline() }}</div>
                                            <div>Required: <time datetime="{{ $delivery['required_date'] }}">{{ $delivery['required_date'] }}</time></div>
                                            <div>Issued: <time datetime="{{ $delivery['issued_at'] }}">{{ \Carbon\CarbonImmutable::parse($delivery['issued_at'])->format('Y-m-d H:i P') }}</time></div>
                                        </td>
                                        <td class="text-break">
                                            <div><strong>Pickup</strong></div>
                                            @forelse(collect($delivery['items'])->pluck('pickup_location')->unique() as $location)
                                                <div>{{ $location ?? 'Not provided' }}</div>
                                            @empty
                                                <div>Not provided</div>
                                            @endforelse
                                            <div class="mt-2"><strong>Destination</strong></div>
                                            <div>{{ $delivery['destination']['department'] ?? $delivery['department'] }}</div>
                                            <div>{{ $delivery['destination']['location'] ?? 'Location not provided' }}</div>
                                            <div>{{ $delivery['destination']['address'] ?? 'Address not provided' }}</div>
                                        </td>
                                        <td class="text-break">
                                            @forelse($delivery['items'] as $item)
                                                <div>{{ $item['name'] }} · {{ $item['quantity'] }} {{ $item['unit'] }}</div>
                                            @empty
                                                No items provided
                                            @endforelse
                                        </td>
                                        <td>@include('reservation.partials.log1-scheduling-blockers', ['delivery' => $delivery])</td>
                                    </tr>
                                @empty
                                    <tr class="empty-state">
                                        <td colspan="5">{{ $paginator->total() === 0 ? 'No issued deliveries are awaiting acknowledgment.' : 'No deliveries on this page.' }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if($paginator->total() > 0)
                    <div class="table-footer">
                        @if($paginator->currentPage() > $paginator->lastPage())
                            <a href="{{ $paginator->url(1) }}" class="btn-outline text-decoration-none" data-log1-navigation>First page</a>
                        @else
                            <div>Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }} · {{ $paginator->total() }} deliveries</div>
                            <x-shared.pagination :paginator="$paginator" aria-label="Delivery pages" data-log1-navigation />
                        @endif
                    </div>
                @endif
            @endisset
        </div>
    </section>
@endsection

@push('scripts')
    <script src="{{ asset('assets/js/reservation/log1-delivery-preview.js') }}"></script>
@endpush
