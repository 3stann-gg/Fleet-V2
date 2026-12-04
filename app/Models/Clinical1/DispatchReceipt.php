<?php

namespace App\Models\Clinical1;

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

    public function operationalReview(): string
    {
        if (in_array('OUTSIDE', [$this->pickup_zone, $this->destination_zone], true)) {
            return 'Unconfirmed outside location. The zone code does not supply an address.';
        }

        return 'Possible internal transfer. Pickup and destination are unconfirmed.';
    }
}
