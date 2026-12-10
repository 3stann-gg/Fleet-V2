<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FuelLog extends Model
{
    /**
     * Fill state recorded at the pump. NULL means the fill state was not recorded (every record
     * created before fill tracking existed); it is never assumed to be a full tank.
     */
    public const FILL_TYPES = [
        'full' => 'Full tank',
        'partial' => 'Partial fill',
    ];

    /**
     * Total cost in pesos, rounded half-up to centavos with decimal (not binary floating-point)
     * arithmetic, from a validated quantity and unit price that have at most two decimals.
     */
    public static function calculateCost(mixed $liters, mixed $pricePerLiter): string
    {
        $product = bcmul(self::decimal($liters), self::decimal($pricePerLiter), 6);

        return bcadd($product, str_starts_with($product, '-') ? '-0.005' : '0.005', 2);
    }

    /**
     * The engine fuel family a vehicle accepts, or null when it cannot be determined.
     */
    public static function fuelFamilyForVehicle(Vehicle $vehicle): ?string
    {
        return self::FUEL_FAMILIES[$vehicle->fuel_type] ?? match ($vehicle->powertrain_type) {
            'diesel' => 'diesel',
            'gasoline' => 'gasoline',
            default => null,
        };
    }

    private static function decimal(mixed $value): string
    {
        $text = is_float($value) ? sprintf('%.6F', $value) : trim((string) $value);

        if (preg_match('/\A-?\d+(\.\d+)?\z/', $text) !== 1) {
            throw new \InvalidArgumentException('A decimal amount is required.');
        }

        return $text;
    }

    /** Liquid fuels that share an engine type. Diesel and gasoline grades never mix. */
    public const FUEL_FAMILIES = [
        'Diesel' => 'diesel',
        'Gasoline' => 'gasoline',
        'Premium Gasoline' => 'gasoline',
    ];

    protected $fillable = [
        'fuel_number',
        'vehicle_id',
        'driver_id',
        'fuel_amount',
        'fill_type',
        'cost_per_liter',
        'cost',
        'odometer',
        'date',
        'refuel_time',
        'fuel_type',
        'fuel_station',
        'receipt_number',
        'payment_method',
        'notes',
    ];

    protected $casts = [
        'fuel_amount' => 'decimal:2',
        'cost_per_liter' => 'decimal:2',
        'cost' => 'decimal:2',
        'odometer' => 'decimal:2',
        'date' => 'date:Y-m-d',
    ];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
