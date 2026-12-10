<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Rule-based dispatch recommendation for decision support.
 *
 * Only pairs the existing dispatch gate marks selectable (Phase 1B eligibility plus
 * the dispatch suitability gate) are ranked; the scorer never re-implements or relaxes
 * those rules. The score is a sum of documented points, not a probability or a trained
 * prediction. Nothing here writes assignments, dispatches or statuses.
 */
class DispatchRecommendationService
{
    public const ALGORITHM_VERSION = 'rule-based-v2';

    public const MAX_SCORE = 60;

    public const MAX_RETURNED_CANDIDATES = 10;

    /** Upper bound on TomTom requests per recommendation request (one per vehicle). */
    public const MAX_TRAFFIC_REQUESTS = 3;

    public const TRAFFIC_TIMEOUT_SECONDS = 5.0;

    /** GPS positions older than this are not treated as the vehicle's current location. */
    public const GPS_FRESH_SECONDS = 120;

    /** @var array<string, array{label: string, max_points: int, source: string}> */
    public const FACTORS = [
        'proximity' => [
            'label' => 'Distance to pickup',
            'max_points' => 15,
            'source' => 'Straight-line distance from a GPS position at most 120 seconds old to the route plan pickup coordinates; 15 points at 0 km down to 0 points at 20 km or more.',
        ],
        'assigned_fit' => [
            'label' => 'Current reservation assignment',
            'max_points' => 10,
            'source' => '5 points when the vehicle and 5 points when the driver match the approved reservation assignment.',
        ],
        'traffic' => [
            'label' => 'Traffic-aware ETA to pickup',
            'max_points' => 15,
            'source' => 'TomTom road ETA (up to 10 points) and traffic delay ratio (up to 5 points). Disabled unless separately enabled.',
        ],
        'energy' => [
            'label' => 'Energy level',
            'max_points' => 10,
            'source' => 'Recorded fuel level for vehicles that use liquid fuel, battery level for battery-electric vehicles: 10 at 75% or more, 8 at 50%, 6 at 35%, 3 at 20%, otherwise 0.',
        ],
        'vehicle_type' => [
            'label' => 'Vehicle type for request',
            'max_points' => 5,
            'source' => 'Recorded vehicle type against the request category. Emergency and patient requests: Ambulance 5, other types 3 (emergency 2). Requests that carry no patient, including medical supply delivery: Ambulance 3, other types 5. Required capabilities are enforced separately before scoring.',
        ],
        'maintenance' => [
            'label' => 'Maintenance outlook',
            'max_points' => 5,
            'source' => 'Existing maintenance advisory: 5 when not due, 3 when due soon.',
        ],
    ];

    public function __construct(
        private DispatchSuitabilityService $suitability,
        private TomTomRoutingService $tomTomRouting,
    ) {}

    /** @return array<string, mixed> */
    public function recommend(Reservation $reservation): array
    {
        $generatedAt = CarbonImmutable::now();
        $comparison = $this->suitability->comparePairs($reservation);
        $evaluated = collect($comparison['candidates']);
        $eligible = $evaluated
            ->filter(fn (array $candidate): bool => ($candidate['pair_selectable'] ?? false) === true)
            ->values();

        $reservation->loadMissing('routePlan');
        $pickup = $this->pickupCoordinates($reservation);
        $vehicles = Vehicle::query()
            ->with('latestLocation')
            ->whereKey($eligible->pluck('vehicle_id')->unique()->values()->all())
            ->get()
            ->keyBy('id');
        $positions = $vehicles->map(fn (Vehicle $vehicle): array => $this->gpsPosition($vehicle, $generatedAt));
        $traffic = $this->trafficEstimates($positions, $pickup, $generatedAt);

        $ranked = $eligible
            ->map(fn (array $candidate): array => $this->scoreCandidate(
                $reservation,
                $candidate,
                $vehicles->get($candidate['vehicle_id']),
                $positions->get($candidate['vehicle_id']),
                $pickup,
                $traffic['results'],
                $traffic['state'],
            ))
            ->sort(fn (array $first, array $second): int => [
                $second['score'],
                count($first['data_gaps']),
                $first['vehicle_id'],
                $first['driver_id'],
            ] <=> [
                $first['score'],
                count($second['data_gaps']),
                $second['vehicle_id'],
                $second['driver_id'],
            ])
            ->values()
            ->map(fn (array $candidate, int $index): array => ['rank' => $index + 1, ...$candidate]);

        return [
            'success' => true,
            'algorithm' => [
                'type' => 'rule_based',
                'version' => self::ALGORITHM_VERSION,
                'max_score' => self::MAX_SCORE,
                'factors' => collect(self::FACTORS)
                    ->map(fn (array $factor, string $key): array => ['key' => $key, ...$factor])
                    ->values()
                    ->all(),
                'ordering' => 'Highest suitability score first, then fewer unavailable factors, then lowest vehicle ID, then lowest driver ID.',
            ],
            'generated_at' => $generatedAt->toIso8601String(),
            'reservation' => [
                'id' => $reservation->id,
                'reservation_number' => $reservation->reservation_number,
                'priority' => $reservation->priority_label,
            ],
            'evaluated_pair_count' => $evaluated->count(),
            'eligible_count' => $eligible->count(),
            'excluded_count' => $evaluated->count() - $eligible->count(),
            'recommended' => $ranked->first(),
            'candidates' => $ranked->take(self::MAX_RETURNED_CANDIDATES)->all(),
            'traffic' => [
                'state' => $traffic['state'],
                'requests' => $traffic['requests'],
                'request_limit' => self::MAX_TRAFFIC_REQUESTS,
            ],
            'message' => $eligible->isEmpty()
                ? ($comparison['no_eligible_pair_message'] ?? 'No vehicle and driver pair currently meets the mandatory dispatch requirements.')
                : "Ranked {$eligible->count()} eligible vehicle and driver ".($eligible->count() === 1 ? 'pair.' : 'pairs.'),
            'notice' => 'Rule-based recommendation. The suitability score is a sum of documented points out of '.self::MAX_SCORE
                .' for pairs that already passed every mandatory dispatch check. It is not a probability or a trained-model prediction. '
                .'Unavailable factors earn no points. The dispatcher makes the final selection.',
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array{state: string, age_seconds: ?int, latitude: ?float, longitude: ?float}|null  $position
     * @param  array{0: float, 1: float}|null  $pickup
     * @param  array<int, array{status: string, points: int, detail: string}>  $trafficResults
     * @return array<string, mixed>
     */
    private function scoreCandidate(
        Reservation $reservation,
        array $candidate,
        ?Vehicle $vehicle,
        ?array $position,
        ?array $pickup,
        array $trafficResults,
        string $trafficState,
    ): array {
        $factors = [
            'proximity' => $this->proximityFactor($position, $pickup),
            'assigned_fit' => $this->assignedFitFactor($reservation, $candidate),
            'traffic' => $trafficResults[$candidate['vehicle_id']] ?? $this->trafficUnavailable($trafficState, $position, $pickup),
            'energy' => $this->energyFactor($candidate, $vehicle),
            'vehicle_type' => $this->vehicleTypeFactor($reservation, $candidate),
            'maintenance' => $this->maintenanceFactor($candidate),
        ];

        $factorList = collect($factors)
            ->map(fn (array $factor, string $key): array => [
                'key' => $key,
                'label' => self::FACTORS[$key]['label'],
                'points' => max(0, min(self::FACTORS[$key]['max_points'], $factor['points'])),
                'max_points' => self::FACTORS[$key]['max_points'],
                'status' => $factor['status'],
                'detail' => $factor['detail'],
            ])
            ->values();

        return [
            'vehicle_id' => $candidate['vehicle_id'],
            'vehicle_label' => $candidate['vehicle_label'],
            'plate_number' => $candidate['plate_number'],
            'vehicle_type' => $candidate['vehicle_type'],
            'powertrain_label' => $candidate['powertrain_label'],
            'driver_id' => $candidate['driver_id'],
            'driver_name' => $candidate['driver_name'],
            'is_current_assignment' => (bool) ($candidate['selected'] ?? false),
            'score' => $factorList->sum('points'),
            'max_score' => self::MAX_SCORE,
            'factors' => $factorList->all(),
            'data_gaps' => $factorList->where('status', 'unavailable')->pluck('label')->values()->all(),
            'advisories' => collect([
                ...($candidate['warnings'] ?? []),
                ...($candidate['information_gaps'] ?? []),
                ...collect($candidate['eligibility']['advisories'] ?? [])->pluck('message')->all(),
            ])->filter()->unique()->values()->all(),
        ];
    }

    /** @return array{0: float, 1: float}|null */
    private function pickupCoordinates(Reservation $reservation): ?array
    {
        $latitude = $reservation->routePlan?->origin_latitude;
        $longitude = $reservation->routePlan?->origin_longitude;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return null;
        }

        return [(float) $latitude, (float) $longitude];
    }

    /** @return array{state: string, age_seconds: ?int, latitude: ?float, longitude: ?float} */
    private function gpsPosition(Vehicle $vehicle, CarbonImmutable $now): array
    {
        $location = $vehicle->latestLocation;

        if ($location === null || $location->latitude === null || $location->longitude === null) {
            return ['state' => 'missing', 'age_seconds' => null, 'latitude' => null, 'longitude' => null];
        }

        if ($location->recorded_at === null) {
            return ['state' => 'undated', 'age_seconds' => null, 'latitude' => null, 'longitude' => null];
        }

        // Signed age from timestamps; Carbon 3 diff methods are signed and would hide stale positions.
        $ageSeconds = $now->getTimestamp() - $location->recorded_at->getTimestamp();

        if ($ageSeconds < -60) {
            return ['state' => 'future', 'age_seconds' => $ageSeconds, 'latitude' => null, 'longitude' => null];
        }

        $ageSeconds = max(0, $ageSeconds);

        return [
            'state' => $ageSeconds <= self::GPS_FRESH_SECONDS ? 'fresh' : 'stale',
            'age_seconds' => $ageSeconds,
            'latitude' => (float) $location->latitude,
            'longitude' => (float) $location->longitude,
        ];
    }

    /**
     * @param  array{state: string, age_seconds: ?int, latitude: ?float, longitude: ?float}|null  $position
     * @param  array{0: float, 1: float}|null  $pickup
     * @return array{status: string, points: int, detail: string}
     */
    private function proximityFactor(?array $position, ?array $pickup): array
    {
        if ($pickup === null) {
            return $this->unavailable('Pickup coordinates are not recorded on the route plan.');
        }

        $gpsIssue = $this->gpsIssue($position);

        if ($gpsIssue !== null) {
            return $this->unavailable($gpsIssue);
        }

        $distanceKm = $this->straightLineKm($position['latitude'], $position['longitude'], $pickup[0], $pickup[1]);

        return [
            'status' => 'scored',
            'points' => (int) round(15 * (1 - min($distanceKm, 20) / 20)),
            'detail' => sprintf(
                'About %.1f km straight-line distance to pickup (not road distance); GPS position is %d seconds old.',
                $distanceKm,
                $position['age_seconds'],
            ),
        ];
    }

    /** @param  array{state: string, age_seconds: ?int, latitude: ?float, longitude: ?float}|null  $position */
    private function gpsIssue(?array $position): ?string
    {
        return match ($position['state'] ?? 'missing') {
            'fresh' => null,
            'stale' => sprintf(
                'Latest GPS position is %s old, so it is not treated as the current location.',
                $this->duration((int) $position['age_seconds']),
            ),
            'future' => 'Latest GPS timestamp is in the future, so the position is not used.',
            'undated' => 'Latest GPS position has no recorded time, so it is not used.',
            default => 'No GPS position is recorded for this vehicle.',
        };
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{status: string, points: int, detail: string}
     */
    private function assignedFitFactor(Reservation $reservation, array $candidate): array
    {
        $vehicleMatches = (int) $reservation->vehicle_id === (int) $candidate['vehicle_id'];
        $driverMatches = (int) $reservation->driver_id === (int) $candidate['driver_id'];

        return [
            'status' => 'scored',
            'points' => ($vehicleMatches ? 5 : 0) + ($driverMatches ? 5 : 0),
            'detail' => match (true) {
                $vehicleMatches && $driverMatches => 'Vehicle and driver are the approved reservation assignment.',
                $vehicleMatches => 'Vehicle matches the approved reservation assignment.',
                $driverMatches => 'Driver matches the approved reservation assignment.',
                default => 'Differs from the approved reservation assignment.',
            },
        ];
    }

    /**
     * One TomTom request per vehicle with a current GPS position, nearest first, capped per request.
     *
     * @param  Collection<int, array{state: string, age_seconds: ?int, latitude: ?float, longitude: ?float}>  $positions
     * @param  array{0: float, 1: float}|null  $pickup
     * @return array{state: string, requests: int, results: array<int, array{status: string, points: int, detail: string}>}
     */
    private function trafficEstimates(Collection $positions, ?array $pickup, CarbonImmutable $now): array
    {
        if (config('services.dispatch_recommendations.traffic_eta_enabled', false) !== true) {
            return ['state' => 'disabled', 'requests' => 0, 'results' => []];
        }

        if (blank(config('services.tomtom.key'))) {
            return ['state' => 'not_configured', 'requests' => 0, 'results' => []];
        }

        if ($pickup === null) {
            return ['state' => 'no_pickup', 'requests' => 0, 'results' => []];
        }

        $ordered = $positions
            ->filter(fn (array $position): bool => $position['state'] === 'fresh')
            ->map(fn (array $position): float => $this->straightLineKm($position['latitude'], $position['longitude'], $pickup[0], $pickup[1]))
            ->sortKeys()
            ->sort()
            ->keys();

        $results = [];
        $requests = 0;

        foreach ($ordered as $vehicleId) {
            if ($requests >= self::MAX_TRAFFIC_REQUESTS) {
                $results[$vehicleId] = $this->unavailable(
                    'Not evaluated: the limit of '.self::MAX_TRAFFIC_REQUESTS.' TomTom requests per recommendation was reached (nearer vehicles were evaluated first).'
                );

                continue;
            }

            $requests++;
            $position = $positions->get($vehicleId);

            try {
                $route = $this->tomTomRouting->calculateRoute(
                    [
                        ['latitude' => $position['latitude'], 'longitude' => $position['longitude']],
                        ['latitude' => $pickup[0], 'longitude' => $pickup[1]],
                    ],
                    $now->toIso8601String(),
                    false,
                    self::TRAFFIC_TIMEOUT_SECONDS,
                );
                $results[$vehicleId] = $this->trafficFactor($route);
            } catch (Throwable) {
                $results[$vehicleId] = $this->unavailable('TomTom could not provide a traffic-aware ETA for this vehicle.');
            }
        }

        return ['state' => 'enabled', 'requests' => $requests, 'results' => $results];
    }

    /**
     * @param  array<string, mixed>  $route
     * @return array{status: string, points: int, detail: string}
     */
    private function trafficFactor(array $route): array
    {
        $travelSeconds = (int) ($route['travel_time_seconds'] ?? $route['live_traffic_travel_time_seconds'] ?? 0);

        if ($travelSeconds <= 0) {
            return $this->unavailable('TomTom did not return a valid traffic-aware ETA.');
        }

        $etaMinutes = round($travelSeconds / 60, 1);
        $etaPoints = match (true) {
            $etaMinutes <= 5 => 10,
            $etaMinutes <= 10 => 8,
            $etaMinutes <= 20 => 6,
            $etaMinutes <= 30 => 4,
            $etaMinutes <= 45 => 2,
            default => 0,
        };

        $liveSeconds = isset($route['live_traffic_travel_time_seconds']) ? (int) $route['live_traffic_travel_time_seconds'] : null;
        $freeFlowSeconds = isset($route['no_traffic_travel_time_seconds']) ? (int) $route['no_traffic_travel_time_seconds'] : null;
        $delaySeconds = $route['traffic_delay_seconds'] ?? (
            $liveSeconds !== null && $freeFlowSeconds !== null ? max(0, $liveSeconds - $freeFlowSeconds) : null
        );

        if ($delaySeconds === null || $freeFlowSeconds === null || $freeFlowSeconds <= 0) {
            return [
                'status' => 'scored',
                'points' => $etaPoints,
                'detail' => sprintf('TomTom traffic-aware road ETA about %.1f minutes; traffic delay was not reported, so no delay points were awarded.', $etaMinutes),
            ];
        }

        $delayRatio = max(0, (int) $delaySeconds) / $freeFlowSeconds;
        $delayPoints = match (true) {
            $delayRatio <= 0.05 => 5,
            $delayRatio <= 0.15 => 4,
            $delayRatio <= 0.30 => 2,
            default => 0,
        };

        return [
            'status' => 'scored',
            'points' => $etaPoints + $delayPoints,
            'detail' => sprintf(
                'TomTom traffic-aware road ETA about %.1f minutes with about %.1f minutes of traffic delay.',
                $etaMinutes,
                max(0, (int) $delaySeconds) / 60,
            ),
        ];
    }

    /**
     * @param  array{state: string, age_seconds: ?int, latitude: ?float, longitude: ?float}|null  $position
     * @param  array{0: float, 1: float}|null  $pickup
     * @return array{status: string, points: int, detail: string}
     */
    private function trafficUnavailable(string $state, ?array $position, ?array $pickup): array
    {
        return match ($state) {
            'disabled' => ['status' => 'disabled', 'points' => 0, 'detail' => 'Traffic-aware ETA is not enabled for recommendations; no TomTom request was made.'],
            'not_configured' => ['status' => 'disabled', 'points' => 0, 'detail' => 'TomTom is not configured; no traffic-aware ETA is available.'],
            'no_pickup' => $this->unavailable('Pickup coordinates are not recorded on the route plan.'),
            default => $this->unavailable(
                'Traffic-aware ETA requires a current GPS position: '.lcfirst((string) $this->gpsIssue($position))
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{status: string, points: int, detail: string}
     */
    private function energyFactor(array $candidate, ?Vehicle $vehicle): array
    {
        $usesLiquidFuel = $vehicle?->supportsLiquidFuel() ?? ($candidate['powertrain_type'] !== 'electric');
        $percent = $usesLiquidFuel ? $candidate['fuel_level_percent'] : $candidate['battery_level_percent'];
        $source = $usesLiquidFuel ? 'Fuel' : 'Battery';

        if ($percent === null) {
            return $this->unavailable("{$source} level is not recorded.");
        }

        $percent = (float) $percent;
        $detail = sprintf('%s level is about %.0f%%.', $source, $percent);

        if ($candidate['powertrain_type'] === 'plug_in_hybrid') {
            $detail .= ' Battery charge is reported separately and is not combined into a range.';
        }

        return [
            'status' => 'scored',
            'points' => match (true) {
                $percent >= 75 => 10,
                $percent >= 50 => 8,
                $percent >= 35 => 6,
                $percent >= 20 => 3,
                default => 0,
            },
            'detail' => $detail,
        ];
    }

    /**
     * Soft vehicle-class preference worth 5 points. It never replaces the mandatory gate:
     * required capabilities, license class and readiness are enforced by DispatchSuitabilityService
     * before a pair is scored, so every candidate reaching this method is already capable.
     *
     * Request categories come from the Reservation model's own helpers:
     * - emergency: Reservation::isEmergencyRequestType()
     * - patient: derived capability "patient_transport", or a request type that requires a patient
     *   name and is not a laboratory specimen request
     * - non-patient: everything else, including medical supply delivery, supplier pickup,
     *   laboratory specimens, equipment, staff and administrative trips
     *
     * Vehicle classes are Vehicle::TYPE_OPTIONS. Ambulance is the patient-care class: it is the
     * only type that requires a professional license (DriverLicenseCompatibilityService).
     *
     * | Category    | Ambulance | Other recorded type | Unrecorded type |
     * |-------------|-----------|---------------------|-----------------|
     * | emergency   | 5         | 2                   | unavailable (0) |
     * | patient     | 5         | 3                   | unavailable (0) |
     * | non-patient | 3         | 5                   | unavailable (0) |
     *
     * The non-patient row keeps ambulances available for patient and emergency requests. It does
     * not rank Service Vehicle, SUV or Motorcycle against each other, because the repository holds
     * no rule that prefers one of them for a request type.
     *
     * @param  array<string, mixed>  $candidate
     * @return array{status: string, points: int, detail: string}
     */
    private function vehicleTypeFactor(Reservation $reservation, array $candidate): array
    {
        $vehicleType = collect(Vehicle::TYPE_OPTIONS)
            ->first(fn (string $type): bool => strcasecmp($type, trim((string) $candidate['vehicle_type'])) === 0);

        if ($vehicleType === null) {
            return $this->unavailable('Vehicle type is not one of the recorded fleet vehicle types.');
        }

        $isAmbulance = $vehicleType === 'Ambulance';

        [$points, $detail] = match ($this->transportCategory($reservation)) {
            'emergency' => $isAmbulance
                ? [5, 'Ambulance suits an emergency request.']
                : [2, "{$vehicleType} is eligible but is not an ambulance for an emergency request."],
            'patient' => $isAmbulance
                ? [5, 'Ambulance suits patient transport.']
                : [3, "{$vehicleType} is eligible for patient transport; an ambulance is the preferred class."],
            default => $isAmbulance
                ? [3, 'Ambulance is eligible, but this request does not carry a patient; other classes keep ambulances available.']
                : [5, "{$vehicleType} suits a request that does not carry a patient."],
        };

        return ['status' => 'scored', 'points' => $points, 'detail' => $detail];
    }

    /** @return 'emergency'|'patient'|'non_patient' */
    private function transportCategory(Reservation $reservation): string
    {
        $requestType = $reservation->request_type;

        if (Reservation::isEmergencyRequestType($requestType)) {
            return 'emergency';
        }

        $derivedCapabilities = $reservation->derivedCapabilities();

        if (in_array('patient_transport', $derivedCapabilities, true)) {
            return 'patient';
        }

        if (Reservation::requiresPatientName($requestType) && ! in_array('laboratory_specimen_transport', $derivedCapabilities, true)) {
            return 'patient';
        }

        return 'non_patient';
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{status: string, points: int, detail: string}
     */
    private function maintenanceFactor(array $candidate): array
    {
        return match ($candidate['maintenance']['state'] ?? null) {
            'not_due' => ['status' => 'scored', 'points' => 5, 'detail' => 'Maintenance is not currently due.'],
            'due_soon' => ['status' => 'scored', 'points' => 3, 'detail' => 'Maintenance is due soon.'],
            'due', 'overdue' => ['status' => 'scored', 'points' => 0, 'detail' => 'Maintenance is due.'],
            default => $this->unavailable('Maintenance schedule information is not sufficient for a due-date check.'),
        };
    }

    /** @return array{status: string, points: int, detail: string} */
    private function unavailable(string $detail): array
    {
        return ['status' => 'unavailable', 'points' => 0, 'detail' => $detail];
    }

    private function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => "{$seconds} seconds",
            $seconds < 7200 => intdiv($seconds, 60).' minutes',
            $seconds < 172800 => intdiv($seconds, 3600).' hours',
            default => intdiv($seconds, 86400).' days',
        };
    }

    private function straightLineKm(float $latitude1, float $longitude1, float $latitude2, float $longitude2): float
    {
        $earthRadiusKm = 6371.0088;
        $latitudeDelta = deg2rad($latitude2 - $latitude1);
        $longitudeDelta = deg2rad($longitude2 - $longitude1);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitude1)) * cos(deg2rad($latitude2)) * sin($longitudeDelta / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
