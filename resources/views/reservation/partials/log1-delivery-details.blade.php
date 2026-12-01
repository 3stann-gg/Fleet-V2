<section class="card mb-3" aria-labelledby="log1-delivery-heading">
    <div class="card-header">
        <div>
            <h2 id="log1-delivery-heading" class="h5 mb-1 text-break">{{ $delivery['delivery_id'] }}</h2>
            <p class="card-subtitle text-break">{{ $delivery['department'] }}</p>
        </div>
    </div>
    <div class="row g-4 p-3 text-break">
        <dl class="col-md-4 mb-0">
            <dt>Delivery status</dt>
            <dd>{{ str($delivery['status'])->headline() }}</dd>
            <dt>Supply status</dt>
            <dd>{{ str($delivery['supply_status'])->headline() }}</dd>
            <dt>Delivery method</dt>
            <dd>{{ $delivery['delivery_method'] ?? 'Not provided' }}</dd>
            <dt>Urgency</dt>
            <dd>{{ str($delivery['urgency'])->headline() }}</dd>
            <dt>Required date (warehouse deadline)</dt>
            <dd><time datetime="{{ $delivery['required_date'] }}">{{ $delivery['required_date'] }}</time></dd>
            <dt>Issued at</dt>
            <dd><time datetime="{{ $delivery['issued_at'] }}">{{ \Carbon\CarbonImmutable::parse($delivery['issued_at'])->format('Y-m-d H:i P') }}</time></dd>
            <dt>Acknowledged at</dt>
            <dd>
                @if($delivery['acknowledged_at'] !== null)
                    <time datetime="{{ $delivery['acknowledged_at'] }}">{{ \Carbon\CarbonImmutable::parse($delivery['acknowledged_at'])->format('Y-m-d H:i P') }}</time>
                @else
                    Not recorded
                @endif
            </dd>
        </dl>
        <dl class="col-md-4 mb-0">
            <dt>Destination department</dt>
            <dd>{{ $delivery['destination']['department'] ?? $delivery['department'] }}</dd>
            <dt>Receiving point</dt>
            <dd>{{ $delivery['destination']['location'] ?? 'Not provided' }}</dd>
            <dt>Destination address</dt>
            <dd>{{ $delivery['destination']['address'] ?? 'Not provided' }}</dd>
            <dt>Delivery time window</dt>
            <dd>
                @if($delivery['delivery_time_window'] !== null)
                    {{ $delivery['delivery_time_window']['start'] }}–{{ $delivery['delivery_time_window']['end'] }}
                    ({{ $delivery['delivery_time_window']['timezone'] }})
                @else
                    Not provided
                @endif
            </dd>
        </dl>
        <dl class="col-md-4 mb-0">
            @foreach(['Pickup contact' => $delivery['pickup_contact'], 'Receiving contact' => $delivery['destination']['contact']] as $label => $contact)
                <dt>{{ $label }}</dt>
                <dd>{{ collect($contact)->filter(fn ($value) => $value !== null)->implode(' · ') ?: 'Not provided' }}</dd>
            @endforeach
        </dl>
    </div>
</section>

<section class="card p-3 mb-3" aria-labelledby="log1-review-heading">
    <h2 id="log1-review-heading" class="h5">Scheduling review</h2>
    @include('reservation.partials.log1-scheduling-blockers', ['delivery' => $delivery])
    @include('reservation.partials.log1-linked-reservation')

    @isset($reviewToken)
        <form method="POST" action="{{ route('reservation.log1-deliveries.book', ['deliveryId' => $delivery['delivery_id']]) }}" class="mt-3">
            @csrf
            <input type="hidden" name="review_token" value="{{ $reviewToken }}">
            <p>Choose the Fleet departure date and time ({{ config('app.timezone') }}). The warehouse deadline and LOG 1 time window are shown for review.</p>
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label" for="log1ScheduleDate">Fleet departure date</label>
                    <input class="filter-select" type="date" name="schedule_date" id="log1ScheduleDate" value="{{ old('schedule_date') }}" required>
                    @error('schedule_date') <div role="alert">{{ $message }}</div> @enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="log1ScheduleTime">Fleet departure time</label>
                    <input class="filter-select" type="time" name="schedule_time" id="log1ScheduleTime" value="{{ old('schedule_time') }}" required>
                    @error('schedule_time') <div role="alert">{{ $message }}</div> @enderror
                </div>
            </div>
            @error('review_token') <p role="alert">{{ $message }}</p> @enderror
            <button type="submit" class="btn-primary">Create Fleet Reservation</button>
        </form>
    @endisset
</section>

<section class="card" aria-labelledby="log1-items-heading">
    <div class="card-header"><h2 id="log1-items-heading" class="h5 mb-0">Items and pickup locations</h2></div>
    <div class="table-responsive">
        <table class="fleet-table" aria-labelledby="log1-items-heading">
            <thead>
                <tr>
                    <th scope="col">SKU</th>
                    <th scope="col">Item</th>
                    <th scope="col">Quantity</th>
                    <th scope="col">Pickup location</th>
                </tr>
            </thead>
            <tbody>
                @forelse($delivery['items'] as $item)
                    <tr>
                        <td class="text-break">{{ $item['sku'] }}</td>
                        <td class="text-break">{{ $item['name'] }}</td>
                        <td>{{ $item['quantity'] }} {{ $item['unit'] }}</td>
                        <td class="text-break">{{ $item['pickup_location'] ?? 'Not provided' }}</td>
                    </tr>
                @empty
                    <tr class="empty-state"><td colspan="4">No items provided.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
