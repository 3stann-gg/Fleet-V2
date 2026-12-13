<?php

namespace App\Services\Clinical1;

use App\Models\Clinical1\DispatchReceipt;
use App\Models\HospitalFacility;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\ReservationCreationValidator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ReservationMapping
{
    private const ON_SITE_ZONES = ['ER', 'WARD', 'MAIN_ENTRANCE'];

    public function __construct(private readonly ReservationCreationValidator $reservationValidation) {}

    /**
     * @return array{pickup: ?HospitalFacility, destination: ?HospitalFacility, blockers: array<string, string>, vehicle_verified: bool, linked_reservation: ?Reservation, validated: array}
     */
    public function assess(DispatchReceipt $receipt, array $proposal = []): array
    {
        return $this->evaluate($receipt, $proposal);
    }

    /**
     * @param  array{schedule_date?: string, schedule_time?: string, priority?: string}  $proposal
     * @return array{request_ref: string, external_id: string, assessment: array}
     */
    public function review(string $externalId, User $reviewer, array $proposal): array
    {
        abort_unless(config('clinical1.enabled') === true && config('clinical1.preview_enabled') === true, 404);
        abort_unless($reviewer->status === 'active' && $reviewer->canViewModule('reservations'), 403);
        $gate = Gate::forUser($reviewer);
        $gate->authorize('reservations.clinical1_transport.view');
        $gate->authorize('create', Reservation::class);

        if (array_diff(array_keys($proposal), ['schedule_date', 'schedule_time', 'priority']) !== []) {
            throw ValidationException::withMessages(['proposal' => 'Only a proposed date, time, and Fleet priority are accepted for review.']);
        }

        $receipt = DispatchReceipt::query()->where('external_id', $externalId)->firstOrFail();

        return [
            'request_ref' => $receipt->request_ref,
            'external_id' => $receipt->external_id,
            'assessment' => $this->evaluate($receipt, $proposal),
        ];
    }

    /**
     * @return array{pickup: ?HospitalFacility, destination: ?HospitalFacility, blockers: array<string, string>, vehicle_verified: bool, linked_reservation: ?Reservation, validated: array}
     */
    private function evaluate(DispatchReceipt $receipt, array $proposal): array
    {
        $pickup = $this->facility($receipt->pickup_zone, $receipt->location_refs['origin'] ?? null);
        $destination = $this->facility($receipt->destination_zone, $receipt->location_refs['destination'] ?? null);
        $linked = $receipt->linkedReservation();
        $blockers = [
            ...$this->locationBlockers($receipt->pickup_zone, $pickup, 'Pickup'),
            ...$this->locationBlockers($receipt->destination_zone, $destination, 'Destination'),
        ];

        $verifiedRoute = $this->routeVerified($receipt, $pickup, $destination);
        if (! $verifiedRoute && in_array($receipt->pickup_zone, self::ON_SITE_ZONES, true)
            && in_array($receipt->destination_zone, self::ON_SITE_ZONES, true)) {
            $blockers['internal_transfer'] = 'Possible internal transfer. Fleet only handles external transport.';
        }
        if (! $verifiedRoute && ! isset($blockers['internal_transfer']) && $pickup !== null && $destination !== null) {
            $blockers['external_route'] = 'The request requires a verified directional route between distinct sites.';
        }
        if ($linked !== null) {
            $blockers['linked_reservation'] = 'This receipt already has a Fleet reservation linkage.';
        }
        if ($receipt->cancelled_at !== null || $receipt->status !== 'REQUESTED') {
            $blockers['lifecycle'] = 'Only a REQUESTED receipt is eligible for reservation review.';
        }
        if (config('clinical1.reservation_creation_enabled') !== true) {
            $blockers['privacy_approval'] = 'Reference-based reservation creation requires operational and privacy approval.';
        }
        if (! ActivationConfiguration::isCompatible()) {
            $blockers['activation_configuration'] = 'Clinic 1 operations are blocked until lifecycle and boarding delivery approvals match.';
        }
        if (config('clinical1.reservation_creation_enabled') === true && $receipt->priority === 'EMERGENCY') {
            $blockers['emergency'] = 'Use the approved manual clinical escalation procedure for emergency requests.';
        }

        $slugs = VehicleRequirements::capabilities($receipt);
        $capabilities = VehicleCapability::query()->whereIn('slug', $slugs)->pluck('id')->all();
        $validCount = $receipt->passenger_count >= 1 && $receipt->passenger_count <= 20;
        if (! $validCount) {
            $blockers['passenger_count'] = 'Confirm a passenger count between 1 and 20.';
        }
        $vehicleVerified = $validCount && count($capabilities) === count($slugs)
            && $this->hasVerifiedVehicle($receipt);
        if (! $vehicleVerified) {
            $blockers['vehicle'] = 'No vehicle has verified passenger seating and all required capabilities. Fleet capabilities require manual confirmation.';
        }

        $validation = $this->reservationValidation->makeForClinical1($receipt, [
            ...array_intersect_key($proposal, array_flip(['schedule_date', 'schedule_time', 'priority'])),
            'pickup_hospital_id' => $pickup?->getKey(),
            'pickup_location' => $pickup?->name,
            'destination_hospital_id' => $destination?->getKey(),
            'destination' => $destination?->name,
            'required_capabilities' => $capabilities,
        ]);
        $errors = $validation->errors();
        if (Reservation::canonicalPriority($proposal['priority'] ?? null) === 'emergency') {
            $blockers['reservation_priority'] = 'Use the approved manual clinical escalation procedure for emergency requests.';
        }

        foreach ($errors->keys() as $field) {
            $blocker = match ($field) {
                'pickup_location', 'pickup_hospital_id' => 'pickup',
                'destination', 'destination_hospital_id' => 'destination',
                'schedule_date', 'schedule_time' => 'schedule',
                'priority' => 'reservation_priority',
                default => $field,
            };
            $blockers[$blocker] ??= match ($blocker) {
                'schedule' => 'A Fleet reviewer must confirm a date and time within the current reservation settings.',
                'reservation_priority' => 'A Fleet reviewer must confirm the reservation priority. The reported Clinic 1 priority is preserved on the receipt.',
                default => $errors->first($field),
            };
        }
        if (! isset($blockers['schedule']) && now()->format('Y-m-d H:i') >= $proposal['schedule_date'].' '.$proposal['schedule_time']) {
            $blockers['schedule'] = 'The proposed start must be in the future.';
        }

        return [
            'pickup' => $pickup,
            'destination' => $destination,
            'blockers' => $blockers,
            'vehicle_verified' => $vehicleVerified,
            'linked_reservation' => $linked,
            'validated' => $blockers === [] ? $validation->validated() : [],
        ];
    }

    public static function assertOperationsEnabled(Reservation $reservation): void
    {
        $receipt = $reservation->clinical1Receipt();
        if ($receipt?->cancelled_at !== null || $receipt?->cancellation_requested_at !== null) {
            throw new RuntimeException('This Clinic 1 transport has a cancellation disposition.');
        }
        if ($receipt !== null
            && (config('clinical1.enabled') !== true || config('clinical1.reservation_creation_enabled') !== true)) {
            throw new RuntimeException('Clinic 1 reservation operations are disabled.');
        }
        if ($receipt !== null && ! ActivationConfiguration::isCompatible()) {
            throw new RuntimeException('Clinic 1 reservation operations are blocked until lifecycle and boarding delivery approvals match.');
        }
    }

    public function assertApproval(Reservation $reservation): void
    {
        if ($this->routeEndpoints($reservation) !== []
            && now()->format('Y-m-d H:i') >= $reservation->schedule_date?->toDateString().' '.substr((string) $reservation->schedule_time, 0, 5)) {
            throw new RuntimeException('The confirmed Clinic 1 departure must still be in the future.');
        }
    }

    /** Apply verified endpoints to the ordinary Fleet route plan. */
    public function bindRoute(Reservation $reservation, array $values): array
    {
        $expected = $this->routeEndpoints($reservation);
        if ($expected === []) {
            return $values;
        }

        if (($values['stops'] ?? []) !== []) {
            throw new RuntimeException('Clinic 1 requires a direct route between the verified facilities.');
        }
        foreach (array_diff_key($expected, array_flip(['origin', 'destination'])) as $field => $coordinate) {
            if (isset($values[$field]) && ! $this->sameCoordinate($values[$field], $coordinate)) {
                throw new RuntimeException('Clinic 1 route coordinates must match the verified facilities.');
            }
        }

        return [...$values, ...$expected];
    }

    public function assertDispatchRoute(Reservation $reservation, ?RoutePlan $route): void
    {
        $expected = $this->routeEndpoints($reservation);
        if ($expected === []) {
            return;
        }

        if ($route === null || $route->status !== 'Ready For Dispatch' || $route->stops()->exists()
            || (int) $route->reservation_id !== (int) $reservation->id
            || $route->departure_date?->toDateString() !== $reservation->schedule_date?->toDateString()
            || substr((string) $route->departure_time, 0, 5) !== substr((string) $reservation->schedule_time, 0, 5)) {
            throw new RuntimeException('Clinic 1 dispatch requires a ready direct route on the verified reservation schedule.');
        }
        foreach ($expected as $field => $value) {
            if (in_array($field, ['origin', 'destination'], true)
                ? $route->{$field} !== $value
                : ! $this->sameCoordinate($route->{$field}, $value)) {
                throw new RuntimeException('Clinic 1 dispatch route no longer matches the verified facilities.');
            }
        }
    }

    private function routeEndpoints(Reservation $reservation): array
    {
        $receipt = $reservation->clinical1Receipt();
        if ($receipt === null) {
            return [];
        }
        self::assertOperationsEnabled($reservation);

        $pickup = $this->facility($receipt->pickup_zone, $receipt->location_refs['origin'] ?? null);
        $destination = $this->facility($receipt->destination_zone, $receipt->location_refs['destination'] ?? null);
        if (! $this->routeVerified($receipt, $pickup, $destination)
            || $pickup->id !== (int) $reservation->pickup_hospital_id
            || $destination->id !== (int) $reservation->destination_hospital_id
            || ! $this->coordinatesAvailable($pickup) || ! $this->coordinatesAvailable($destination)) {
            throw new RuntimeException('Clinic 1 requires approved facility IDs and coordinates for this route.');
        }

        return [
            'origin' => $pickup->name,
            'origin_latitude' => $pickup->latitude,
            'origin_longitude' => $pickup->longitude,
            'destination' => $destination->name,
            'destination_latitude' => $destination->latitude,
            'destination_longitude' => $destination->longitude,
        ];
    }

    private function routeVerified(DispatchReceipt $receipt, ?HospitalFacility $pickup, ?HospitalFacility $destination): bool
    {
        $routes = config('clinical1.verified_routes');

        $origin = $receipt->location_refs['origin'] ?? null;
        $end = $receipt->location_refs['destination'] ?? null;
        $external = ($receipt->pickup_zone === 'OUTSIDE') !== ($receipt->destination_zone === 'OUTSIDE');
        $locations = config('clinical1.external_locations');
        $pickupSite = is_array($locations) && is_array($locations[$origin] ?? null) ? ($locations[$origin]['site_ref'] ?? null) : null;
        $destinationSite = is_array($locations) && is_array($locations[$end] ?? null) ? ($locations[$end]['site_ref'] ?? null) : null;

        return $external && $origin !== null && $end !== null && is_array($routes)
            && is_string($pickupSite) && filled($pickupSite) && is_string($destinationSite) && filled($destinationSite)
            && strcasecmp(trim($pickupSite), trim($destinationSite)) !== 0
            && ($routes[$origin.'>'.$end] ?? false) === true
            && $pickup !== null && $destination !== null && $pickup->id !== $destination->id
            && $this->coordinatesAvailable($pickup) && $this->coordinatesAvailable($destination)
            && ($pickup->latitude !== $destination->latitude || $pickup->longitude !== $destination->longitude);
    }

    private function coordinatesAvailable(HospitalFacility $facility): bool
    {
        return is_numeric($facility->latitude) && abs((float) $facility->latitude) <= 90
            && is_numeric($facility->longitude) && abs((float) $facility->longitude) <= 180;
    }

    private function sameCoordinate(mixed $stored, string $expected): bool
    {
        return is_numeric($stored) && number_format((float) $stored, 7, '.', '') === $expected;
    }

    private function facility(string $zone, ?string $reference): ?HospitalFacility
    {
        $locations = config('clinical1.external_locations');
        $entry = is_array($locations) ? ($locations[$reference] ?? null) : null;
        $facilityId = is_array($entry) && ($entry['zone'] ?? null) === $zone ? ($entry['facility_id'] ?? null) : null;
        if ($zone !== 'OUTSIDE' && $reference === null) {
            $zones = config('clinical1.verified_zones');
            $facilityId = is_array($zones) ? ($zones[$zone] ?? null) : null;
        }

        if (! is_int($facilityId) || $facilityId < 1) {
            return null;
        }

        $facility = HospitalFacility::query()->where('status', true)->find($facilityId);

        if (! filled($facility?->name) || ! filled($facility?->address)) {
            return null;
        }
        if ($zone === 'OUTSIDE' && (! filled($facility->city) || ! filled($facility->province))) {
            return null;
        }

        return $facility;
    }

    /** @return array<string, string> */
    private function locationBlockers(string $zone, ?HospitalFacility $facility, string $endpoint): array
    {
        $key = strtolower($endpoint);
        if ($zone === 'OUTSIDE' && $facility === null) {
            return [$key => 'Unconfirmed outside location. '.$endpoint.' requires a complete, verified address.'];
        }
        if ($facility === null) {
            return [$key => $endpoint.' zone '.$zone.' has no verified active facility mapping.'];
        }

        return [];
    }

    private function hasVerifiedVehicle(DispatchReceipt $receipt): bool
    {
        $roster = config('clinical1.verified_vehicles');

        return is_array($roster) && Vehicle::query()->with('capabilities')
            ->whereKey(array_filter(array_keys($roster), 'is_int'))
            ->get()->contains(fn (Vehicle $vehicle): bool => VehicleRequirements::matches($receipt, $vehicle));
    }
}
