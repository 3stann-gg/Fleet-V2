<?php

namespace App\Services;

use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for the vehicle's current odometer.
 *
 * vehicles.current_odometer is the authoritative current reading. Operational events (fuel,
 * charging, trip log, post-trip checklist, maintenance completion, authorized vehicle edit) feed
 * it only through record(), always on a row locked by the caller's transaction:
 *
 *  - a higher reading advances it (forward-only);
 *  - an equal reading changes nothing, so duplicate events cannot corrupt it;
 *  - a lower reading never lowers it. It is accepted as a historical record only when its event
 *    time provably precedes the latest recorded reading (or, for trip logs and maintenance
 *    completion that already accepted lower readings, when no reading time exists yet);
 *    otherwise it is rejected. Lowering it is possible only through applyCorrection(), which
 *    VehicleOdometerCorrectionService calls after a different, authorized user approves a request.
 */
class VehicleOdometerService
{
    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_UNKNOWN = 'unknown';

    public const MAX_READING_KM = 9999999;

    public const SOURCES = [
        'vehicle_record' => 'Vehicle registration',
        'vehicle_update' => 'Authorized vehicle update',
        'fuel_log' => 'Fuel transaction',
        'charging_log' => 'Charging transaction',
        'trip_log' => 'Trip log',
        'post_trip_checklist' => 'Post-trip checklist',
        'maintenance_completion' => 'Maintenance completion',
        'odometer_correction' => 'Approved odometer correction',
    ];

    public const STATE_LABELS = [
        'verified_zero' => 'Verified 0 km',
        'recorded' => 'Recorded reading',
        'legacy_recorded' => 'Recorded (source not tracked)',
        'unconfirmed' => 'Unconfirmed (stored 0 km before odometer tracking)',
        'unknown' => 'Unknown',
    ];

    /** Sources whose lower readings were historically accepted without changing the vehicle. */
    private const UNPROVEN_HISTORICAL_SOURCES = ['trip_log', 'maintenance_completion'];

    /**
     * Validation rules for an odometer reading in kilometres.
     *
     * @return list<string>
     */
    public static function rules(bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'numeric', 'min:0', 'max:'.self::MAX_READING_KM, 'decimal:0,2'];
    }

    /**
     * @return array{state: string, label: string, reading_km: float|null, stored_km: float, source: ?string, source_label: ?string, recorded_at: ?string, gap: ?string}
     */
    public function state(Vehicle $vehicle): array
    {
        $stored = (float) $vehicle->current_odometer;
        $state = $this->classify($vehicle);

        return [
            'state' => $state,
            'label' => self::STATE_LABELS[$state],
            'reading_km' => $this->reliableReading($vehicle),
            'stored_km' => $stored,
            'source' => $vehicle->odometer_source,
            'source_label' => self::SOURCES[$vehicle->odometer_source] ?? null,
            'recorded_at' => $vehicle->odometer_recorded_at?->toIso8601String(),
            'gap' => match ($state) {
                'unknown' => 'The odometer reading is unknown. Mileage-based calculations are unavailable until a reading is recorded.',
                'unconfirmed' => 'The stored 0 km predates odometer tracking and may mean "not recorded". Mileage-based calculations treat it as unconfirmed.',
                default => null,
            },
        ];
    }

    public function reliableReading(Vehicle $vehicle): ?float
    {
        return in_array($this->classify($vehicle), ['unknown', 'unconfirmed'], true)
            ? null
            : (float) $vehicle->current_odometer;
    }

    /**
     * Mark a newly registered vehicle's odometer as unknown. The NOT NULL column keeps 0 as a
     * placeholder; the status makes clear it is not a reading.
     */
    public function markUnknown(Vehicle $vehicle): void
    {
        $vehicle->forceFill([
            'current_odometer' => 0,
            'odometer_status' => self::STATUS_UNKNOWN,
            'odometer_source' => null,
            'odometer_recorded_at' => null,
        ])->save();
    }

    /**
     * Apply a validated reading to a vehicle row the caller has locked.
     *
     * @return 'advanced'|'unchanged'|'historical'
     *
     * @throws ValidationException
     */
    public function record(
        Vehicle $vehicle,
        mixed $reading,
        CarbonInterface $occurredAt,
        string $source,
        string $field = 'odometer',
        bool $dateOnly = false,
    ): string {
        if (! array_key_exists($source, self::SOURCES)) {
            throw new \InvalidArgumentException("Unknown odometer source [{$source}].");
        }

        if (! is_numeric($reading) || ! is_finite((float) $reading) || (float) $reading < 0 || (float) $reading > self::MAX_READING_KM) {
            throw ValidationException::withMessages([$field => 'Enter a valid odometer reading in kilometres.']);
        }

        $reading = round((float) $reading, 2);
        $baseline = $this->reliableReading($vehicle);
        $isEarlier = $this->precedesLatestReading($vehicle, $occurredAt, $dateOnly);

        if ($baseline === null || $reading > $baseline) {
            if ($baseline !== null && $isEarlier) {
                throw ValidationException::withMessages([
                    $field => 'This reading is dated before the vehicle\'s latest recorded reading ('.$this->format($baseline).' km) but is higher than it. Check the date and odometer.',
                ]);
            }

            $this->advance($vehicle, $reading, $occurredAt, $source, $dateOnly);

            return 'advanced';
        }

        if ($reading === $baseline) {
            if ($vehicle->odometer_status === null) {
                $this->advance($vehicle, $reading, $occurredAt, $source, $dateOnly);
            }

            return 'unchanged';
        }

        if ($isEarlier || ($vehicle->odometer_recorded_at === null && in_array($source, self::UNPROVEN_HISTORICAL_SOURCES, true))) {
            return 'historical';
        }

        throw ValidationException::withMessages([
            $field => 'Odometer reading cannot be lower than the vehicle\'s current mileage ('.$this->format($baseline).' km). Lowering the current odometer needs an approved odometer correction.',
        ]);
    }

    /**
     * Lower the current odometer to an approved corrected reading on a vehicle row the caller has
     * locked. Only VehicleOdometerCorrectionService may call this, after approval.
     */
    public function applyCorrection(Vehicle $vehicle, float $correctedReading, CarbonInterface $approvedAt): void
    {
        if (! is_finite($correctedReading) || $correctedReading < 0 || $correctedReading > self::MAX_READING_KM) {
            throw new \InvalidArgumentException('Corrected odometer reading is out of range.');
        }

        $vehicle->forceFill([
            'current_odometer' => round($correctedReading, 2),
            'odometer_status' => self::STATUS_CONFIRMED,
            'odometer_source' => 'odometer_correction',
            'odometer_recorded_at' => CarbonImmutable::instance($approvedAt)->setTimezone((string) config('app.timezone')),
        ])->save();
    }

    private function classify(Vehicle $vehicle): string
    {
        $stored = (float) $vehicle->current_odometer;

        return match (true) {
            $vehicle->odometer_status === self::STATUS_UNKNOWN => 'unknown',
            $vehicle->odometer_status === self::STATUS_CONFIRMED && $stored === 0.0 => 'verified_zero',
            $vehicle->odometer_status === self::STATUS_CONFIRMED => 'recorded',
            $stored > 0 => 'legacy_recorded',
            default => 'unconfirmed',
        };
    }

    private function precedesLatestReading(Vehicle $vehicle, CarbonInterface $occurredAt, bool $dateOnly): bool
    {
        $latest = $vehicle->odometer_recorded_at;

        if ($latest === null) {
            return false;
        }

        $timezone = (string) config('app.timezone');
        $latest = CarbonImmutable::instance($latest)->setTimezone($timezone);
        $occurred = CarbonImmutable::instance($occurredAt)->setTimezone($timezone);

        return $dateOnly
            ? $occurred->toDateString() < $latest->toDateString()
            : $occurred->lessThan($latest);
    }

    private function advance(Vehicle $vehicle, float $reading, CarbonInterface $occurredAt, string $source, bool $dateOnly): void
    {
        $recordedAt = CarbonImmutable::instance($occurredAt)->setTimezone((string) config('app.timezone'));

        if ($dateOnly) {
            $recordedAt = $recordedAt->startOfDay();
        }

        $latest = $vehicle->odometer_recorded_at;

        $vehicle->forceFill([
            'current_odometer' => $reading,
            'odometer_status' => self::STATUS_CONFIRMED,
            'odometer_source' => $source,
            'odometer_recorded_at' => $latest !== null && $recordedAt->lessThan($latest) ? $latest : $recordedAt,
        ])->save();
    }

    private function format(float $value): string
    {
        return number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2);
    }
}
