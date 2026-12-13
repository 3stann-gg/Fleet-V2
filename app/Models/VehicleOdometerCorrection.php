<?php

namespace App\Models;

use Database\Factories\VehicleOdometerCorrectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleOdometerCorrection extends Model
{
    /** @use HasFactory<VehicleOdometerCorrectionFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Pending approval',
        self::STATUS_APPROVED => 'Approved and applied',
        self::STATUS_REJECTED => 'Rejected',
    ];

    /** Every column is written by VehicleOdometerCorrectionService only. */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'current_reading_km' => 'decimal:2',
            'corrected_reading_km' => 'decimal:2',
            'current_recorded_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
