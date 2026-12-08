<?php

namespace App\Models\Clinical1;

use App\Models\Reservation;
use Database\Factories\Clinical1\DispatchReceiptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class DispatchReceipt extends Model
{
    /** @use HasFactory<DispatchReceiptFactory> */
    use HasFactory;

    protected $table = 'clinical1_dispatch_receipts';

    protected $attributes = ['status' => 'REQUESTED'];

    protected $fillable = [
        'external_id', 'idempotency_digest', 'reference_digest', 'payload_digest',
        'request_ref', 'priority', 'pickup_zone', 'destination_zone', 'needs', 'passenger_count', 'location_refs',
    ];

    protected $hidden = ['idempotency_digest', 'reference_digest', 'payload_digest', 'location_refs', 'cancellation_reason_code'];

    protected function casts(): array
    {
        return [
            'needs' => 'array', 'passenger_count' => 'integer', 'location_refs' => 'array',
            'pickup_arrived_at' => 'datetime', 'boarded_at' => 'datetime', 'cancelled_at' => 'datetime',
            'cancellation_requested_at' => 'datetime', 'driver_stop_confirmed_at' => 'datetime',
            'cancellation_notification_queued' => 'boolean',
            'pickup_departed_at' => 'datetime', 'destination_departed_at' => 'datetime', 'safe_delivered_at' => 'datetime',
        ];
    }

    public function awaitingSafeStop(): bool
    {
        return $this->cancellation_requested_at !== null && $this->cancelled_at === null;
    }

    public function reservations(): BelongsToMany
    {
        return $this->belongsToMany(Reservation::class, 'clinical1_reservation_links', 'receipt_id', 'reservation_id')
            ->select(['reservations.id', 'reservations.reservation_number', 'reservations.driver_id', 'reservations.department', 'reservations.status']);
    }

    public function linkedReservation(): ?Reservation
    {
        return $this->reservations()->first();
    }
}
