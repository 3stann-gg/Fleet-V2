<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\HospitalFacility;
use App\Models\InternalRouteEstimateAttestation;
use App\Models\Reservation;
use App\Models\RouteEstimateProvenance;
use App\Models\RoutePlan;
use App\Models\User;
use App\Support\Log1ReservationIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class InternalRouteEstimateAttestationService
{
    public const DEPARTMENT = 'Logistics';

    public function __construct(private RouteEstimateProvenanceService $provenance) {}

    /** @return array{origin: string, destination: string, address: string, department: string}|null */
    public function routeDefaults(Reservation $reservation): ?array
    {
        if (! Reservation::isSupplyDeliveryType($reservation->request_type)) {
            return null;
        }

        $link = Log1ReservationIdentity::link($reservation);
        if ($link === null || $reservation->log1_delivery_identity === null) {
            return null;
        }

        return [
            'origin' => trim((string) $reservation->pickup_location),
            'destination' => trim((string) $link->receiving_point),
            'address' => trim((string) $reservation->destination),
            'department' => self::DEPARTMENT,
        ];
    }

    public function requireRouteDefaults(Reservation $reservation): ?array
    {
        if (! Log1ReservationIdentity::requiresInternalRouting($reservation)) {
            return null;
        }
        $defaults = $this->routeDefaults($reservation);
        if ($defaults === null || $reservation->archived_at !== null
            || $defaults['origin'] === '' || $defaults['destination'] === '' || $defaults['address'] === '') {
            throw ValidationException::withMessages(['reservation' => 'The LOG 1 delivery link or its required routing locations are unavailable.']);
        }

        return $defaults;
    }

    /** @return list<array{latitude: float, longitude: float}>|null */
    public function trustedProviderCoordinates(Reservation $reservation): ?array
    {
        $defaults = $this->routeDefaults($reservation);
        if ($defaults === null) {
            return null;
        }
        $mappings = collect(config('services.log1.internal_route_facilities'))
            ->filter(fn ($mapping) => is_array($mapping)
                && ($mapping['pickup'] ?? null) === $defaults['origin']
                && ($mapping['receiving_point'] ?? null) === $defaults['destination']
                && ($mapping['address'] ?? null) === $defaults['address']);
        if ($mappings->count() !== 1) {
            return null;
        }
        $mapping = $mappings->first();
        $ids = [$mapping['pickup_facility_id'] ?? null, $mapping['destination_facility_id'] ?? null];
        if ($ids[0] === $ids[1] || collect($ids)->contains(fn ($id) => ! is_int($id) || $id < 1)) {
            return null;
        }
        $facilities = HospitalFacility::on($reservation->getConnectionName())->where('status', true)
            ->whereIn('id', $ids)->get()->keyBy('id');
        $points = [];
        foreach ($ids as $id) {
            $point = $facilities->get($id);
            if ($point === null || ! is_numeric($point->latitude) || ! is_numeric($point->longitude)
                || abs((float) $point->latitude) > 90 || abs((float) $point->longitude) > 180) {
                return null;
            }
            $points[] = ['latitude' => (float) $point->latitude, 'longitude' => (float) $point->longitude];
        }

        return $points[0] !== $points[1] ? $points : null;
    }

    /** Return server-owned coordinates after verifying that the request used the approved locations. */
    public function requireProviderCoordinates(Reservation $reservation, array $coordinates): array
    {
        $trusted = $this->trustedProviderCoordinates($reservation);
        if (! $this->matchesProviderCoordinates($trusted, $coordinates)) {
            throw new HttpResponseException(response()->json([
                'success' => false, 'code' => 'ROUTE_INTERNAL_COORDINATES_UNTRUSTED',
                'message' => 'Approved facility coordinates are required for this LOG 1 route. Use internal manual attestation if they are unavailable.',
            ], 422));
        }

        return $trusted;
    }

    public function withApprovedCoordinates(Reservation $reservation, array $validated): array
    {
        $origin = ['latitude' => $validated['origin_latitude'] ?? null, 'longitude' => $validated['origin_longitude'] ?? null];
        $destination = ['latitude' => $validated['destination_latitude'] ?? null, 'longitude' => $validated['destination_longitude'] ?? null];
        $stops = $validated['stops'] ?? [];
        if (collect($stops)->contains(fn ($stop) => isset($stop['latitude']) || isset($stop['longitude']))) {
            throw ValidationException::withMessages(['stops' => 'Internal stops use manual routing without public coordinates.']);
        }
        if (isset($origin['latitude']) || isset($destination['latitude'])) {
            [$origin, $destination] = $this->requireProviderCoordinates($reservation, $stops === [] ? [$origin, $destination] : []);

            return [
                ...$validated,
                'origin_latitude' => $origin['latitude'], 'origin_longitude' => $origin['longitude'],
                'destination_latitude' => $destination['latitude'], 'destination_longitude' => $destination['longitude'],
            ];
        }

        return $validated;
    }

    private function matchesProviderCoordinates(?array $trusted, array $coordinates): bool
    {
        if ($trusted === null || ! array_is_list($coordinates) || count($coordinates) !== 2) {
            return false;
        }
        foreach ($trusted as $index => $expected) {
            foreach ($expected as $axis => $value) {
                if (! is_numeric($coordinates[$index][$axis] ?? null) || (float) $coordinates[$index][$axis] !== $value) {
                    return false;
                }
            }
        }

        return true;
    }

    public function assertEligible(RoutePlan $route, Reservation $reservation, User $actor): void
    {
        if (! $actor->hasRole('dispatcher') || ! Gate::forUser($actor)->allows('update', $route)) {
            throw new AuthorizationException('Only an authorized Dispatcher can attest an internal estimate.');
        }
        if (! in_array($route->status, ['Draft', 'Planned'], true) || $reservation->dispatch()->exists()) {
            throw ValidationException::withMessages(['route' => 'Attestation requires a Draft or Planned route without a dispatch.']);
        }
        $defaults = $this->routeDefaults($reservation);
        if ($defaults === null || Reservation::isEmergencyPriority($reservation->priority)
            || ! $this->matchesReservation($route, $reservation, $defaults)) {
            throw ValidationException::withMessages([
                'reservation' => 'Attestation requires an approved, non-emergency LOG 1 delivery with saved Logistics route details.',
            ]);
        }
    }

    /** @return array{attestation_available: bool, attestation: ?array}|null */
    public function presentation(RoutePlan $route, User $actor): ?array
    {
        $route->loadMissing('reservation');
        $defaults = $route->reservation ? $this->routeDefaults($route->reservation) : null;
        if ($defaults === null) {
            return null;
        }

        $attestation = $this->currentAttestation($route);
        $canAttest = false;
        if ($this->attestationStorageReady($route)) {
            try {
                $this->assertEligible($route, $route->reservation, $actor);
                $canAttest = true;
            } catch (AuthorizationException|ValidationException) {
            }
        }

        $canCalculate = $route->reservation->status === 'Approved'
            && in_array($route->status, ['Draft', 'Planned'], true)
            && ! $route->reservation->dispatch()->exists()
            && Gate::forUser($actor)->allows('update', $route);

        return [
            ...$defaults,
            'attestation_available' => $canAttest,
            'manual_estimate_allowed' => ! Reservation::isEmergencyPriority($route->reservation->priority),
            'review_snapshot' => $canAttest ? $this->reviewSnapshot($route) : null,
            'provider_coordinates' => $canCalculate && $route->stops->isEmpty() ? $this->trustedProviderCoordinates($route->reservation) : null,
            'attestation' => $attestation === null ? null : [
                'measurement_method' => $attestation->measurement_method,
                'attested_at_utc' => CarbonImmutable::parse($attestation->getRawOriginal('attested_at_utc'), 'UTC')->toIso8601String(),
            ],
        ];
    }

    public function currentAttestation(RoutePlan $route, bool $forTripStart = false): ?InternalRouteEstimateAttestation
    {
        $route->loadMissing(['reservation', 'stops']);
        $reservation = $route->reservation;
        $defaults = $reservation ? $this->routeDefaults($reservation) : null;
        if ($defaults === null || Reservation::isEmergencyPriority($reservation->priority)
            || ! $this->matchesReservation($route, $reservation, $defaults, $forTripStart)
            || ! in_array($route->status, ['Draft', 'Planned', 'Ready For Dispatch'], true)
            || (float) $route->estimated_distance <= 0 || (int) $route->estimated_time <= 0
            || ! $this->attestationStorageReady($route)) {
            return null;
        }

        $connection = $route->getConnection()->getName();
        $provenance = RouteEstimateProvenance::on($connection)
            ->where('route_plan_id', $route->id)->where('current_marker', 1)->first();
        if ($provenance === null || $this->provenance->summary($route, $provenance)['status'] !== 'manual_unverified') {
            return null;
        }

        $attestation = InternalRouteEstimateAttestation::on($connection)
            ->where('route_plan_id', $route->id)
            ->where('reservation_id', $reservation->id)
            ->where('route_estimate_provenance_id', $provenance->id)
            ->where('estimate_revision', $route->estimate_revision)->first();

        return $attestation !== null
            && hash_equals($attestation->route_snapshot_hash, $this->attestationFingerprint($route))
            && $attestation->same_campus_confirmed
            && in_array($attestation->measurement_method, InternalRouteEstimateAttestation::MEASUREMENT_METHODS, true)
            && trim($attestation->verification_notes) !== ''
            && $attestation->attested_by_user_id !== null
            && $attestation->attested_at_utc !== null
                ? $attestation : null;
    }

    /** Return the readiness evidence consumed by a LOG 1 route or null for other workflows. */
    public function assertReady(RoutePlan $route, bool $forTripStart = false): ?string
    {
        $route->loadMissing(['reservation', 'stops']);
        $reservation = $route->reservation;
        $defaults = $reservation ? $this->requireRouteDefaults($reservation) : null;
        if ($defaults === null) {
            return null;
        }
        if ($this->matchesReservation($route, $reservation, $defaults, $forTripStart)
            && (float) $route->estimated_distance > 0 && (int) $route->estimated_time > 0) {
            if ($this->provenance->persistedSummary($route)['status'] === 'current_planned'
                && $route->stops->isEmpty()
                && $this->matchesProviderCoordinates($this->trustedProviderCoordinates($reservation), [
                    ['latitude' => $route->origin_latitude, 'longitude' => $route->origin_longitude],
                    ['latitude' => $route->destination_latitude, 'longitude' => $route->destination_longitude],
                ])) {
                return 'current_planned';
            }
            if ($this->currentAttestation($route, $forTripStart) !== null) {
                return 'internal_manual_attestation';
            }
        }

        $message = Reservation::isEmergencyPriority($reservation->priority)
            ? 'Emergency LOG 1 routes need current verified routing evidence before dispatch.'
            : 'LOG 1 routes need current verified routing evidence or an attested internal manual estimate before dispatch.';

        throw ValidationException::withMessages(['estimate' => $message]);
    }

    /** The caller must hold the route and reservation locks before checking trip-start evidence. */
    public function assertReadyForTripStart(Reservation $reservation, ?RoutePlan $route): void
    {
        if (! Log1ReservationIdentity::requiresInternalRouting($reservation)) {
            return;
        }

        if ($route?->status !== 'Ready For Dispatch') {
            throw ValidationException::withMessages(['route' => 'A Ready For Dispatch LOG 1 route is required before starting the trip.']);
        }

        $route->setRelation('reservation', $reservation);
        $this->assertReady($route, forTripStart: true);
    }

    /** @param array<string, mixed> $input */
    public function submitManualEstimate(RoutePlan $route, User $actor, int $expectedRevision, array $input): void
    {
        if (is_string($input['verification_notes'] ?? null)) {
            $input['verification_notes'] = trim($input['verification_notes']);
        }
        $validated = Validator::make($input, [
            'estimated_distance' => ['required', 'numeric', 'min:0.01', 'max:100', 'decimal:0,2'],
            'estimated_time' => ['required', 'integer', 'between:1,1440'],
            'measurement_method' => ['required', Rule::in(InternalRouteEstimateAttestation::MEASUREMENT_METHODS)],
            'verification_notes' => ['required', 'string', 'min:20', 'max:2000'],
            'same_campus_confirmed' => ['required', 'accepted'],
            'review_snapshot' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();

        if (! $this->attestationStorageReady($route)
            || ! (new RouteEstimateProvenanceReadinessService)->installed($route->getConnection())) {
            throw ValidationException::withMessages(['estimate' => 'Manual estimate storage is unavailable.']);
        }

        $this->provenance->writeManualEstimate(
            $route->getConnection()->getName(),
            $route->id,
            $route->reservation_id,
            $expectedRevision,
            $actor->id,
            ['route' => [
                'estimated_distance' => number_format((float) $validated['estimated_distance'], 2, '.', ''),
                'estimated_time' => (int) $validated['estimated_time'],
                'optimization_strategy' => 'Internal Manual',
                'optimization_score' => null,
                'origin_latitude' => null,
                'origin_longitude' => null,
                'destination_latitude' => null,
                'destination_longitude' => null,
            ]],
            function (RoutePlan $locked, Reservation $reservation, User $actor) use ($validated, $expectedRevision): bool {
                $this->assertEligible($locked, $reservation, $actor);
                $locked->setRelation('reservation', $reservation);
                if ((int) $locked->estimate_revision !== $expectedRevision || ! hash_equals($this->reviewSnapshot($locked), $validated['review_snapshot'])) {
                    throw new HttpResponseException(response()->json([
                        'message' => 'The reviewed route changed. Reopen it and review the current route details.',
                    ], 409));
                }

                return true;
            },
            function (Connection $connection, RoutePlan $saved, array $result) use ($actor, $validated): AuditLog {
                if ($result['summary']['status'] !== 'manual_unverified' || $result['provenance_id'] === null) {
                    throw new RuntimeException('Could not record manual estimate provenance.');
                }
                $model = new InternalRouteEstimateAttestation;
                if (InternalRouteEstimateAttestation::on($connection->getName())->where('route_plan_id', $saved->id)
                    ->where('estimate_revision', $saved->estimate_revision)->exists()) {
                    throw ValidationException::withMessages(['estimate' => 'This estimate revision is already attested.']);
                }
                $model->setConnection($connection->getName())->forceFill([
                    'route_plan_id' => $saved->id,
                    'reservation_id' => $saved->reservation_id,
                    'route_estimate_provenance_id' => $result['provenance_id'],
                    'estimate_revision' => $saved->estimate_revision,
                    'route_snapshot_hash' => $this->attestationFingerprint($saved),
                    'measurement_method' => $validated['measurement_method'],
                    'verification_notes' => trim($validated['verification_notes']),
                    'same_campus_confirmed' => true,
                    'attested_by_user_id' => $actor->id,
                    'attested_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
                if (! $model->save() || ! $this->currentAttestation($saved)?->is($model)) {
                    throw new RuntimeException('The saved manual attestation is invalid.');
                }

                return AuditLogService::log(
                    module: 'Route Planning',
                    action: 'Attested Internal Estimate',
                    description: 'Attested an internal LOG 1 route estimate.',
                    record: $saved,
                    newValues: [
                        'attestation_id' => $model->id,
                        'estimate_revision' => $saved->estimate_revision,
                        'measurement_method' => $model->measurement_method,
                    ],
                    connection: $connection->getName(),
                );
            },
            recordUnchanged: true,
        );
    }

    private function attestationStorageReady(RoutePlan $route): bool
    {
        $schema = $route->getConnection()->getSchemaBuilder();

        return $schema->hasTable('route_estimate_provenances') && (new InternalRouteAttestationSchema)->installed($route->getConnection());
    }

    public function reviewSnapshot(RoutePlan $route): string
    {
        return hash_hmac('sha256', $this->attestationFingerprint($route).'|'.$route->estimate_revision.'|'.$route->status, (string) config('app.key'));
    }

    private function attestationFingerprint(RoutePlan $route): string
    {
        $route->loadMissing(['reservation', 'stops']);
        $reservation = $route->reservation;
        $link = Log1ReservationIdentity::link($reservation);

        return hash('sha256', json_encode([
            $this->provenance->fingerprint($route),
            $link?->source,
            $link?->delivery_id,
            $reservation->destination,
        ], JSON_THROW_ON_ERROR));
    }

    private function matchesReservation(RoutePlan $route, Reservation $reservation, array $defaults, bool $forTripStart = false): bool
    {
        return (int) $route->reservation_id === $reservation->id
            && $reservation->status === ($forTripStart ? 'Scheduled' : 'Approved')
            && $reservation->archived_at === null
            && $defaults['origin'] !== '' && $defaults['destination'] !== '' && $defaults['address'] !== ''
            && $route->origin === $defaults['origin'] && $route->destination === $defaults['destination']
            && $route->department === $defaults['department']
            && $route->departure_date?->toDateString() === $reservation->schedule_date?->toDateString()
            && $route->departure_time === $reservation->schedule_time;
    }
}
