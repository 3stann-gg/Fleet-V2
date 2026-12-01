@if(($bookingBlockers ?? []) === [] && $delivery['scheduling_blockers'] === [] && $delivery['status'] === 'ready_for_scheduling' && $delivery['items'] !== [])
    <p class="mb-0">No scheduling blockers reported.</p>
@else
    <ul class="mb-0 ps-3">
        @if(in_array('fleet_eligibility_unconfirmed', $delivery['scheduling_blockers'], true))
            <li>Fleet eligibility is unconfirmed.</li>
        @endif
        @if(in_array('delivery_not_designated_for_fleet', $delivery['scheduling_blockers'], true))
            <li>LOG 1 has not designated this delivery for Fleet transportation.</li>
        @endif
        @if(in_array('destination_unresolved', $delivery['scheduling_blockers'], true))
            <li>Destination information is missing. A receiving point and address are required.</li>
        @endif
        @if(in_array('delivery_acknowledged', $delivery['scheduling_blockers'], true))
            <li>The department has already acknowledged this delivery.</li>
        @endif
        @if($delivery['status'] !== 'ready_for_scheduling' || in_array('delivery_not_fully_issued', $delivery['scheduling_blockers'], true))
            <li>This delivery is not ready for scheduling.</li>
        @endif
        @if($delivery['items'] === [])
            <li>Item information is missing.</li>
        @endif
        @if($delivery['items'] !== [] && in_array('pickup_unresolved', $bookingBlockers ?? [], true))
            <li>A pickup location is required for each item.</li>
        @endif
        @if(in_array('multiple_pickup_locations', $bookingBlockers ?? [], true))
            <li>Items have multiple pickup locations. Review this delivery manually.</li>
        @endif
        @if(in_array('location_too_long', $bookingBlockers ?? [], true))
            <li>A pickup or destination field exceeds the Fleet reservation length limit.</li>
        @endif
        @if(in_array('urgency_unrecognized', $bookingBlockers ?? [], true))
            <li>Review this delivery’s urgency before creating a Fleet reservation.</li>
        @endif
    </ul>
@endif
