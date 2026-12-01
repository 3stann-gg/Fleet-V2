@extends('layouts.app')

@section('title', 'Supplier Pickup Preview | HIMS Fleet')

@section('content')
    <section class="page-wrapper fleet-module-workspace" data-fleet-module="reservations">
        <div class="vehicle-page reservation-page">
            <div class="page-header">
                <div>
                    <h1>{{ ($detail ?? false) ? 'Supplier Pickup Details' : 'Supplier Pickup Preview' }}</h1>
                    <p>Review supplier ASNs and their transportation requirements.</p>
                </div>
                <a href="{{ route(($detail ?? false) ? 'reservation.supplier-pickups.index' : 'reservation.index', absolute: false) }}" class="btn-outline text-decoration-none">
                    <i class="ph ph-arrow-left" aria-hidden="true"></i> {{ ($detail ?? false) ? 'Back to Supplier Pickups' : 'Back to Reservations' }}
                </a>
            </div>

            @unless($detail ?? false)
                <details class="card p-3 mb-3">
                    <summary>Automatic polling {{ $pollStatus['enabled'] ? 'enabled' : 'disabled' }}</summary>
                    <dl class="row mt-3 mb-0">
                        <dt class="col-sm-5">Last attempted poll (UTC)</dt>
                        <dd class="col-sm-7">{{ $pollStatus['last_attempted_at'] ?? 'Not recorded' }}</dd>
                        <dt class="col-sm-5">Last complete scan (UTC)</dt>
                        <dd class="col-sm-7">{{ $pollStatus['last_complete_at'] ?? 'Not recorded' }}</dd>
                        <dt class="col-sm-5">Records in last complete scan</dt>
                        <dd class="col-sm-7">{{ $pollStatus['last_complete_count'] ?? 'Not recorded' }}</dd>
                        <dt class="col-sm-5">Last scan outcome</dt>
                        <dd class="col-sm-7">{{ $pollStatus['outcome'] ?? 'Not recorded' }}</dd>
                        <dt class="col-sm-5">Records seen in last scan</dt>
                        <dd class="col-sm-7">{{ $pollStatus['last_scan_count'] ?? 'Not recorded' }}</dd>
                        <dt class="col-sm-5">Last scan duration</dt>
                        <dd class="col-sm-7">{{ $pollStatus['duration_ms'] === null ? 'Not recorded' : $pollStatus['duration_ms'].' ms' }}</dd>
                        <dt class="col-sm-5">Last error</dt>
                        <dd class="col-sm-7">{{ $pollStatus['last_error'] ?? 'None recorded' }}</dd>
                        @if($pollStatus['retry_after_until'] !== null)
                            <dt class="col-sm-5">HIMS cooldown ends (UTC)</dt>
                            <dd class="col-sm-7">{{ $pollStatus['retry_after_until'] }}</dd>
                        @endif
                    </dl>
                </details>
            @endunless

            @isset($message)
                <div class="card p-3" role="alert">{{ $message }}</div>
            @else
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Supplier pickups</h2>
                        @isset($paginator)
                        <form method="GET" action="{{ route('reservation.supplier-pickups.index', absolute: false) }}" class="d-flex flex-wrap align-items-center gap-2">
                            <label for="supplierPickupsPageSize">Per page</label>
                            <input type="number" class="filter-select" id="supplierPickupsPageSize" name="per_page"
                                   min="1" max="100" required value="{{ $paginator->perPage() }}">
                            <button type="submit" class="btn-outline">Apply</button>
                        </form>
                        @endisset
                    </div>
                    <div class="table-responsive">
                        <table class="fleet-table" aria-label="Supplier pickups">
                            <thead>
                                <tr>
                                    <th scope="col">ASN and purchase order</th>
                                    <th scope="col">Status and arrival</th>
                                    <th scope="col">Supplier and pickup</th>
                                    <th scope="col">Destination facility</th>
                                    <th scope="col">Items</th>
                                    <th scope="col">Scheduling review</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse(($pickups ?? $paginator) as $pickup)
                                    <tr>
                                        <td class="text-break">
                                            <strong>{{ $pickup['asn_number'] }}</strong>
                                            <div>{{ $pickup['purchase_order_number'] }}</div>
                                            @isset($paginator)
                                                <a href="{{ route('reservation.supplier-pickups.show', ['asn' => $pickup['asn_number']], absolute: false) }}"
                                                   class="btn-outline btn-sm mt-2 text-decoration-none"
                                                   aria-label="View Details for {{ $pickup['asn_number'] }}">View Details</a>
                                            @endisset
                                        </td>
                                        <td class="text-break">
                                            <strong>{{ $pickup['status'] === 'ready_for_pickup' ? 'Awaiting supplier pickup' : str($pickup['status'])->headline() }}</strong>
                                            <div>Expected arrival: {{ $pickup['expected_arrival_date'] ?? 'Not provided' }}</div>
                                        </td>
                                        <td class="text-break">
                                            <strong>{{ $pickup['supplier']['name'] ?? 'Supplier not provided' }}</strong>
                                            <div>{{ $pickup['supplier']['pickup_address'] ?? 'Address not provided' }}</div>
                                            <div>{{ $pickup['supplier']['pickup_location'] ?? 'Location not provided' }}</div>
                                            @can('reservations.supplier_pickups.contacts.view')
                                                @if($pickup['supplier']['contact_name'] !== null || $pickup['supplier']['contact_phone'] !== null)
                                                    <div class="mt-2">Contact: {{ $pickup['supplier']['contact_name'] }} {{ $pickup['supplier']['contact_phone'] }}</div>
                                                @endif
                                            @endcan
                                        </td>
                                        <td class="text-break">{{ $pickup['destination']['facility'] ?? 'Not provided' }}</td>
                                        <td class="text-break">
                                            @forelse($pickup['items'] as $item)
                                                <div>{{ $item['name'] }} · {{ $item['quantity'] }} {{ $item['unit'] }}</div>
                                            @empty
                                                No items provided
                                            @endforelse
                                        </td>
                                        <td>
                                            <div>Cold chain: {{ match ($pickup['is_cold_chain']) { true => 'Required', false => 'Not required', null => 'Unconfirmed' } }}</div>
                                            @if($pickup['scheduling_blockers'] === [])
                                                <div>No scheduling blockers reported.</div>
                                            @else
                                                <ul class="mb-0 ps-3">
                                                    @foreach($pickup['scheduling_blockers'] as $blocker)
                                                        <li>{{ $blocker }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr class="empty-state">
                                        <td colspan="6">{{ $paginator->total() === 0 ? 'No supplier pickups are available.' : 'No supplier pickups on this page.' }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                @if(isset($paginator) && $paginator->total() > 0)
                    <div class="table-footer">
                        @if($paginator->currentPage() > $paginator->lastPage())
                            <a href="{{ $paginator->url(1) }}" class="btn-outline text-decoration-none">First page</a>
                        @else
                            <div>Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }} · {{ $paginator->total() }} pickups</div>
                            <x-shared.pagination :paginator="$paginator" aria-label="Supplier pickup pages" />
                        @endif
                    </div>
                @endif
            @endisset
        </div>
    </section>
@endsection
