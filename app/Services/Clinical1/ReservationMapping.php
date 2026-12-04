<?php

namespace App\Services\Clinical1;

use App\Models\Clinical1\DispatchReceipt;
use App\Models\HospitalFacility;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\ReservationCreationValidator;

final class ReservationMapping
{
    private const ON_SITE_ZONES = ['ER', 'WARD', 'MAIN_ENTRANCE'];

    private const NEED_CAPABILITIES = [
        'stretcher_required' => 'stretcher_equipped',
        'oxygen_support' => 'oxygen_equipment_available',
        'wheelchair' => 'wheelchair_accessible',
    ];

    public function __construct(private readonly ReservationCreationValidator $reservationValidation) {}

    /**
     * @return array{pickup: ?HospitalFacility, destination: ?HospitalFacility, blockers: array<string, string>, vehicle_verified: bool, linked_reservation: ?Reservation}
     */
    public function assess(DispatchReceipt $receipt): array
    {
        $pickup = $this->facility($receipt->pickup_zone);
        $destination = $this->facility($receipt->destination_zone);
        $linked = $receipt->linkedReservation();
        $blockers = [
            ...$this->locationBlockers($receipt->pickup_zone, $pickup, 'Pickup'),
            ...$this->locationBlockers($receipt->destination_zone, $destination, 'Destination'),
        ];

        if (in_array($receipt->pickup_zone, self::ON_SITE_ZONES, true)
            && in_array($receipt->destination_zone, self::ON_SITE_ZONES, true)) {
            $blockers['internal_transfer'] = 'Possible internal transfer. Confirm whether this request needs a Fleet vehicle.';
        }
        if ($linked !== null) {
            $blockers['linked_reservation'] = 'This receipt already has a Fleet reservation linkage.';
        }

        $slugs = ['patient_transport'];
        foreach (self::NEED_CAPABILITIES as $need => $slug) {
            if (($receipt->needs[$need] ?? false) === true) {
                $slugs[] = $slug;
            }
        }
        $capabilities = VehicleCapability::query()->whereIn('slug', $slugs)->pluck('id')->all();
        $validCount = $receipt->passenger_count >= 1 && $receipt->passenger_count <= 20;
        if (! $validCount) {
            $blockers['passenger_count'] = 'Confirm a passenger count between 1 and 20.';
        }
        $vehicleVerified = $validCount && count($capabilities) === count($slugs)
            && $this->hasVerifiedVehicle($receipt->passenger_count, $slugs);
        if (! $vehicleVerified) {
            $blockers['vehicle'] = 'No vehicle has verified passenger seating and all required capabilities. Fleet capabilities require manual confirmation.';
        }

        $validation = $this->reservationValidation->make([
            'request_type' => 'patient_transfer',
            'pickup_hospital_id' => $pickup?->getKey(),
            'pickup_location' => $pickup?->name,
            'destination_hospital_id' => $destination?->getKey(),
            'destination' => $destination?->name,
            'required_capabilities' => $capabilities,
        ])->errors();

        foreach ($validation->keys() as $field) {
            $blocker = match ($field) {
                'pickup_location', 'pickup_hospital_id' => 'pickup',
                'destination', 'destination_hospital_id' => 'destination',
                'patient_name' => 'reservation_patient_name',
                'schedule_date', 'schedule_time' => 'schedule',
                'priority' => 'reservation_priority',
                default => $field,
            };
            $blockers[$blocker] ??= match ($blocker) {
                'reservation_patient_name' => 'Fleet currently requires a patient name for this reservation type. An approved privacy-preserving workflow is required.',
                'schedule' => 'A Fleet reviewer must confirm a date and time within the current reservation settings.',
                'reservation_priority' => 'A Fleet reviewer must confirm the reservation priority. The reported Clinic 1 priority is preserved on the receipt.',
                default => $validation->first($field),
            };
        }

        return [
            'pickup' => $pickup,
            'destination' => $destination,
            'blockers' => $blockers,
            'vehicle_verified' => $vehicleVerified,
            'linked_reservation' => $linked,
        ];
    }

    private function facility(string $zone): ?HospitalFacility
    {
        $mappings = config('clinical1.verified_zones');
        $facilityId = is_array($mappings) ? ($mappings[$zone] ?? null) : null;
        if (! in_array($zone, self::ON_SITE_ZONES, true) || ! is_int($facilityId) || $facilityId < 1) {
            return null;
        }

        $facility = HospitalFacility::query()->where('status', true)->find($facilityId);

        return filled($facility?->name) && filled($facility?->address) ? $facility : null;
    }

    /** @return array<string, string> */
    private function locationBlockers(string $zone, ?HospitalFacility $facility, string $endpoint): array
    {
        $key = strtolower($endpoint);
        if ($zone === 'OUTSIDE') {
            return [$key => 'Unconfirmed outside location. '.$endpoint.' requires a complete, verified address.'];
        }
        if ($facility === null) {
            return [$key => $endpoint.' zone '.$zone.' has no verified active facility mapping.'];
        }

        return [];
    }

    /** @param list<string> $slugs */
    private function hasVerifiedVehicle(int $passengerCount, array $slugs): bool
    {
        $roster = config('clinical1.verified_vehicles');
        if (! is_array($roster) || $roster === []) {
            return false;
        }

        $roster = array_filter($roster, static function ($verification, $vehicleId) use ($passengerCount, $slugs): bool {
            return is_int($vehicleId) && $vehicleId > 0 && is_array($verification)
                && is_int($verification['passenger_seats'] ?? null) && $verification['passenger_seats'] >= $passengerCount
                && is_array($verification['capabilities'] ?? null)
                && collect($slugs)->every(fn (string $slug): bool => in_array($slug, $verification['capabilities'], true));
        }, ARRAY_FILTER_USE_BOTH);

        return Vehicle::query()->with('capabilities')->whereKey(array_keys($roster))
            ->whereNull('archived_at')->where('status', 'Available')->where('capacity', '>=', $passengerCount)
            ->get()->contains(fn (Vehicle $vehicle): bool => $vehicle->isOperationallyReady()
                && $vehicle->capabilityAdvisory($slugs)['state'] === 'suitable');
    }
}
