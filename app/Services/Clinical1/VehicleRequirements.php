<?php

namespace App\Services\Clinical1;

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Vehicle;

final class VehicleRequirements
{
    private const CAPABILITIES = [
        'stretcher_required' => 'stretcher_equipped',
        'oxygen_support' => 'oxygen_equipment_available',
        'wheelchair' => 'wheelchair_accessible',
    ];

    /** @return list<string> */
    public static function capabilities(DispatchReceipt $receipt): array
    {
        $slugs = ['patient_transport'];
        foreach (self::CAPABILITIES as $need => $slug) {
            if (($receipt->needs[$need] ?? false) === true) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    public static function matches(DispatchReceipt $receipt, Vehicle $vehicle): bool
    {
        $roster = config('clinical1.verified_vehicles');
        $verification = is_array($roster) ? ($roster[$vehicle->getKey()] ?? null) : null;
        $seats = $receipt->passenger_count;
        $slugs = self::capabilities($receipt);

        return $seats >= 1 && $seats <= 20
            && is_array($verification)
            && is_int($verification['passenger_seats'] ?? null) && $verification['passenger_seats'] >= $seats
            && is_array($verification['capabilities'] ?? null)
            && collect($slugs)->every(fn (string $slug): bool => in_array($slug, $verification['capabilities'], true))
            && $vehicle->archived_at === null && $vehicle->status === 'Available'
            && $vehicle->capacity >= $seats && $vehicle->isOperationallyReady()
            && $vehicle->capabilityAdvisory($slugs)['state'] === 'suitable';
    }
}
