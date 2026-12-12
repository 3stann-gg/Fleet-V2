<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An explicitly configured preventive maintenance plan for one vehicle.
 *
 * Intervals come only from a recorded basis (manufacturer documentation or authorized
 * maintenance personnel). The anchor is the last verified service, or the acquisition
 * for a brand-new vehicle's first service. A missing anchor is never assumed.
 */
class VehicleMaintenancePlan extends Model
{
    public const TYPE_FIRST_SERVICE = 'first_service';

    public const TYPE_PERIODIC = 'periodic';

    public const TYPE_LABELS = [
        self::TYPE_FIRST_SERVICE => 'Brand-new first service',
        self::TYPE_PERIODIC => 'Periodic preventive service',
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_RETIRED = 'retired';

    public const TIME_UNITS = ['weeks', 'months'];

    public const BASIS_SOURCES = [
        'manufacturer_manual' => 'Manufacturer owner or service manual',
        'manufacturer_dealer' => 'Manufacturer or authorized dealer instruction',
        'authorized_personnel' => 'Authorized maintenance personnel assessment',
    ];

    public const MAX_TIME_INTERVAL = [
        'weeks' => 104,
        'months' => 60,
    ];

    public const MAX_MILEAGE_INTERVAL_KM = 200000;

    protected $fillable = [
        'vehicle_id',
        'plan_type',
        'status',
        'vehicle_condition',
        'time_interval_value',
        'time_interval_unit',
        'preserve_month_end',
        'mileage_interval_km',
        'basis_source',
        'basis_reference',
        'anchor_date',
        'anchor_odometer',
        'last_completed_maintenance_id',
        'completed_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'time_interval_value' => 'integer',
        'preserve_month_end' => 'boolean',
        'mileage_interval_km' => 'integer',
        'anchor_date' => 'date:Y-m-d',
        'anchor_odometer' => 'decimal:2',
        'completed_at' => 'datetime',
    ];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function maintenances(): HasMany
    {
        return $this->hasMany(Maintenance::class);
    }

    public function lastCompletedMaintenance(): BelongsTo
    {
        return $this->belongsTo(Maintenance::class, 'last_completed_maintenance_id');
    }

    public function hasTimeInterval(): bool
    {
        return $this->time_interval_value !== null && $this->time_interval_unit !== null;
    }

    public function hasMileageInterval(): bool
    {
        return $this->mileage_interval_km !== null;
    }
}
