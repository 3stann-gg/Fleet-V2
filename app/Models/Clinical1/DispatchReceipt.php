<?php

namespace App\Models\Clinical1;

use App\Models\Reservation;
use Database\Factories\Clinical1\DispatchReceiptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class DispatchReceipt extends Model
{
    /** @use HasFactory<DispatchReceiptFactory> */
    use HasFactory;

    protected $table = 'clinical1_dispatch_receipts';

    protected $attributes = ['status' => 'REQUESTED'];

    protected $fillable = [
        'external_id', 'idempotency_digest', 'reference_digest', 'payload_digest',
        'request_ref', 'priority', 'pickup_zone', 'destination_zone', 'needs', 'passenger_count',
    ];

    protected $hidden = ['idempotency_digest', 'reference_digest', 'payload_digest'];

    protected function casts(): array
    {
        return ['needs' => 'array', 'passenger_count' => 'integer'];
    }

    public function linkedReservation(): ?Reservation
    {
        return Reservation::query()
            ->join('clinical1_reservation_links', 'clinical1_reservation_links.reservation_id', '=', 'reservations.id')
            ->where('clinical1_reservation_links.receipt_id', $this->getKey())
            ->first(['reservations.id', 'reservations.reservation_number', 'reservations.driver_id', 'reservations.department']);
    }
}
