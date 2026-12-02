<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Dispatch extends Model
{
    public const STATUSES = [
        'Pending',
        'Assigned',
        'En Route',
        'Arrived',
        'Completed',
        'Cancelled',
    ];

    public const TRANSITIONS = [
        'Pending' => ['Cancelled'],
        'Assigned' => ['En Route', 'Cancelled'],
        'En Route' => ['Arrived', 'Cancelled'],
        'Arrived' => ['Completed'],
        'Completed' => [],
        'Cancelled' => [],
    ];

    protected $table = 'dispatch';

    protected $fillable = [
        'dispatch_number',
        'reservation_id',
        'dispatch_date',
        'departure_time',
        'arrival_time',
        'trip_status',
        'remarks',
        'archived_at',
        'archived_by',
        'accepted_at',
        'accepted_by',
        'started_at',
        'arrived_at',
        'completed_at',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
        'accepted_at' => 'datetime',
        'started_at' => 'datetime',
        'arrived_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'archived_by'
        );
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    public function reassignments(): HasMany
    {
        return $this->hasMany(DispatchReassignment::class);
    }

    public function tripLog(): HasOne
    {
        return $this->hasOne(
            TripLog::class,
            'dispatch_id'
        );
    }

    public function preTripChecklist(): HasOne
    {
        return $this->hasOne(PreTripChecklist::class);
    }

    public function postTripChecklist(): HasOne
    {
        return $this->hasOne(PostTripChecklist::class);
    }

    public function sanitationLogs(): HasMany
    {
        return $this->hasMany(SanitationLog::class);
    }

    public function trafficViolations(): HasMany
    {
        return $this->hasMany(TrafficViolation::class);
    }
}
