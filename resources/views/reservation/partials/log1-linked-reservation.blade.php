@if(isset($linkedReservation) && Gate::allows('view', $linkedReservation))
    <div class="mt-3">
        <p class="mb-2">
            <strong>{{ $linkedReservation->reservation_number }}</strong>
            · {{ $linkedReservation->status }}
            @if($linkedReservation->archived_at) · Archived @endif
        </p>
        <a href="{{ route('reservation.index', ['view_reservation' => $linkedReservation->id]) }}"
           class="btn-outline text-decoration-none">View Fleet Reservation</a>
    </div>
@endif
