<?php

use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\HospitalFacility;
use App\Models\InternalRouteEstimateAttestation;
use App\Models\PreTripChecklist;
use App\Models\Reservation;
use App\Models\RouteEstimateProvenance;
use App\Models\RoutePlan;
use App\Models\TripLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AuditLogService;
use App\Services\InternalRouteEstimateAttestationService;
use App\Support\Log1ReservationIdentity;
use Carbon\CarbonImmutable;
use Database\Seeders\HospitalFacilitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function internalRouteReservation(array $overrides = [], bool $linked = true): Reservation
{
    $vehicle = Vehicle::create([
        'plate_number' => 'SYN-'.Str::random(7), 'vehicle_type' => 'Service Vehicle', 'lto_vehicle_category' => 'M1',
        'department' => 'Logistics', 'brand' => 'Synthetic', 'model' => 'Synthetic', 'capacity' => 4, 'status' => 'Available',
        'powertrain_type' => 'gasoline', 'fuel_type' => 'Gasoline', 'tank_capacity' => 50, 'current_fuel' => 35,
        'current_odometer' => 100, 'transmission_type' => 'automatic', 'insurance_expiry' => '2027-11-20', 'readiness_status' => 'ready',
    ]);
    $driver = Driver::create([
        'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => Str::uuid(),
        'license_class' => 'Professional', 'clutch_authorization' => 'AT', 'license_expiry' => '2027-11-20',
        'contact_number' => '09000000000', 'email' => Str::uuid().'@example.invalid',
        'assigned_vehicle_id' => $vehicle->id, 'status' => 'Available',
    ]);
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);

    $reservation = Reservation::create([
        'reservation_number' => 'SYN-RSV-'.Str::uuid(), 'request_type' => 'medical_supply_delivery',
        'department' => 'Synthetic Fleet Operations', 'pickup_location' => 'Synthetic Main Warehouse',
        'destination' => '1 Synthetic Hospital Road', 'priority' => 'urgent', 'status' => 'Approved',
        'schedule_date' => '2026-11-20', 'schedule_time' => '10:15:00',
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
        ...$overrides,
    ]);
    if ($linked) {
        $deliveryId = 'MR-SYNTHETIC-'.Str::uuid();
        DB::table('log1_delivery_reservations')->insert([
            'source' => 'log1-staging', 'delivery_id' => $deliveryId,
            'reservation_id' => $reservation->id, 'intent_digest' => str_repeat('a', 64),
            'receiving_point' => 'Synthetic Main Building, 3rd Floor, Ward',
        ]);
        $reservation->forceFill(['log1_delivery_identity' => Log1ReservationIdentity::digest('log1-staging', $deliveryId)])->save();
    }

    return $reservation;
}

function internalRouteDraft(Reservation $reservation, array $overrides = []): RoutePlan
{
    return RoutePlan::create([
        'route_number' => 'SYN-ROUTE-'.Str::uuid(), 'reservation_id' => $reservation->id,
        'status' => 'Draft', 'priority' => $reservation->priority, 'department' => 'Logistics',
        'departure_date' => $reservation->schedule_date, 'departure_time' => $reservation->schedule_time,
        'origin' => $reservation->pickup_location, 'destination' => 'Synthetic Main Building, 3rd Floor, Ward',
        ...$overrides,
    ])->refresh();
}

function internalAttestationPayload(RoutePlan $route, array $overrides = []): array
{
    return [
        'expected_estimate_revision' => $route->estimate_revision,
        'review_snapshot' => app(InternalRouteEstimateAttestationService::class)->reviewSnapshot($route->fresh()),
        'estimated_distance' => '0.24', 'estimated_time' => 7,
        'measurement_method' => 'on_site_measurement',
        'verification_notes' => 'Synthetic test measurement using the campus service corridor.',
        'same_campus_confirmed' => true, ...$overrides,
    ];
}

function internalApprovedCoordinates(RoutePlan $route): array
{
    $facilities = HospitalFacility::query()->whereNotNull('latitude')->whereNotNull('longitude')->orderBy('id')->limit(2)->get();
    config(['services.log1.internal_route_facilities' => [[
        'pickup' => $route->origin, 'receiving_point' => $route->destination, 'address' => $route->reservation->destination,
        'pickup_facility_id' => $facilities[0]->id, 'destination_facility_id' => $facilities[1]->id,
    ]]]);

    return $facilities->map(fn (HospitalFacility $facility): array => [
        'latitude' => (float) $facility->latitude, 'longitude' => (float) $facility->longitude,
    ])->all();
}

function internalRouteUpdatePayload(RoutePlan $route, array $overrides = []): array
{
    return [
        ...$route->only(['origin', 'destination', 'department', 'origin_latitude', 'origin_longitude',
            'destination_latitude', 'destination_longitude', 'estimated_distance', 'estimated_time', 'optimization_strategy']),
        'expected_estimate_revision' => $route->estimate_revision, ...$overrides,
    ];
}

beforeEach(function (): void {
    expect(app()->environment())->toBe('testing')->and(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:')->and(config('database.connections.sqlite.url'))->toBeFalsy();
    config(['database.connections.internal_route_test' => config('database.connections.sqlite')]);
    $this->artisan('migrate', ['--database' => 'internal_route_test', '--no-interaction' => true])->assertExitCode(0);
    DB::setDefaultConnection('internal_route_test');
    config(['services.log1.internal_route_facilities' => []]);
    $this->travelTo(CarbonImmutable::parse('2026-11-12T00:10:00Z'));
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    Http::preventStrayRequests();
});

it('confirms supplier coordinates under revision control and clears readiness without changing addresses', function () {
    $reservation = internalRouteReservation(['request_type' => 'supplier_pickup', 'status' => 'Approved'], linked: false);
    $route = internalRouteDraft($reservation, ['status' => 'Ready For Dispatch', 'estimated_distance' => '2.00', 'estimated_time' => 8]);
    $url = route('route-planning.supplier-coordinates', $route);
    $input = ['expected_estimate_revision' => $route->estimate_revision,
        'origin_latitude' => 10.001, 'origin_longitude' => 120.001, 'destination_latitude' => 10.002, 'destination_longitude' => 120.002];
    $dispatcher = auth()->user();
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))->postJson($url, $input)->assertForbidden();
    $this->actingAs($dispatcher)->postJson($url, [...$input, 'origin_latitude' => 92])->assertUnprocessable();
    $this->postJson($url, array_diff_key($input, ['destination_longitude' => true]))->assertUnprocessable();
    $this->postJson($url, $input)->assertOk()->assertJsonPath('routePlan.supplier_coordinates_confirmed', true)
        ->assertJsonPath('routePlan.status', 'Planned')->assertJsonPath('routePlan.estimated_time', null)
        ->assertJsonPath('routePlan.origin', $reservation->pickup_location)->assertJsonPath('routePlan.destination', $reservation->destination);
    $this->assertDatabaseHas('audit_logs', ['action' => 'Confirmed Supplier Coordinates', 'auditable_id' => $route->id]);
    $this->postJson($url, $input)->assertConflict();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route->refresh(), ['status' => 'Ready For Dispatch']))->assertUnprocessable();
    $this->putJson(route('route-planning.update', $route), internalRouteUpdatePayload($route, ['origin_latitude' => 11]))
        ->assertUnprocessable()->assertJsonValidationErrors('origin_latitude');
    $internal = internalRouteDraft(internalRouteReservation());
    $this->postJson(route('route-planning.supplier-coordinates', $internal), $input)->assertForbidden();
});

afterEach(function (): void {
    expect(DB::connection('internal_route_test')->transactionLevel())->toBe(0);
    DB::setDefaultConnection('sqlite');
    DB::purge('internal_route_test');
});

it('prefills the approved LOG 1 route and takes its location and schedule from Fleet records', function () {
    $reservation = internalRouteReservation();
    $this->getJson(route('route-planning.availableReservations'))->assertOk()
        ->assertJsonPath('reservations.0.internal_route_only', true)
        ->assertJsonPath('reservations.0.internal_route_defaults', [
            'origin' => 'Synthetic Main Warehouse', 'destination' => 'Synthetic Main Building, 3rd Floor, Ward',
            'address' => '1 Synthetic Hospital Road', 'department' => 'Logistics',
        ]);
    $created = $this->postJson(route('route-planning.store'), [
        'reservation_id' => $reservation->id,
        'origin' => 'Ignore', 'destination' => 'Ignore', 'status' => 'Ready For Dispatch',
    ])->assertCreated()
        ->assertJsonPath('routePlan.status', 'Draft')
        ->assertJsonPath('routePlan.internal_route_only', true)
        ->assertJsonPath('routePlan.origin', 'Synthetic Main Warehouse')
        ->assertJsonPath('routePlan.destination', 'Synthetic Main Building, 3rd Floor, Ward')
        ->assertJsonPath('routePlan.department', 'Logistics')
        ->assertJsonPath('routePlan.priority', 'urgent')
        ->assertJsonPath('routePlan.departure_date', '2026-11-20')
        ->assertJsonPath('routePlan.departure_time', '10:15:00')
        ->assertJsonPath('routePlan.origin_latitude', null)
        ->assertJsonPath('routePlan.estimated_distance', null);
    $this->getJson(route('route-planning.show', $created->json('routePlan.id')))->assertOk()
        ->assertJsonPath('routePlan.internal_route_only', true)
        ->assertJsonPath('internalRoute.attestation_available', true);
    Http::assertNothingSent();
});

it('returns the authoritative internal marker on route mutations and the route list', function () {
    $route = internalRouteDraft(internalRouteReservation());
    $this->putJson(route('route-planning.update', $route), internalRouteUpdatePayload($route, ['notes' => 'Synthetic review updated']))
        ->assertOk()->assertJsonPath('routePlan.internal_route_only', true);
    foreach (['archive', 'restore'] as $operation) {
        $this->postJson(route('route-planning.'.$operation, $route), ['expected_estimate_revision' => $route->refresh()->estimate_revision])
            ->assertOk()->assertJsonPath('routePlan.internal_route_only', true);
    }
    $this->getJson('/route-planning?show_archived=1')->assertOk()
        ->assertJsonPath('routePlans.0.internal_route_only', true);
    Http::assertNothingSent();
});

it('records measurement, provenance and audit then preserves the Draft to Planned to Ready lifecycle', function () {
    $route = internalRouteDraft(internalRouteReservation());
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))
        ->assertOk()->assertJsonPath('routePlan.status', 'Draft')
        ->assertJsonPath('estimateProvenance.status', 'manual_unverified')
        ->assertJsonPath('internalRoute.attestation.measurement_method', 'on_site_measurement')
        ->assertJsonPath('internalRoute.attestation.attested_at_utc', '2026-11-12T00:10:00+00:00')
        ->assertDontSee('Synthetic test measurement');

    $route->refresh();
    expect($route->estimated_distance)->toBe('0.24')->and($route->estimated_time)->toBe(7)
        ->and($route->origin_latitude)->toBeNull()->and($route->destination_longitude)->toBeNull();
    $attestation = InternalRouteEstimateAttestation::sole();
    expect($attestation->provenance->calculation_mode)->toBe('manual')
        ->and($attestation->attested_by_user_id)->toBe(auth()->id());
    $this->assertDatabaseHas('audit_logs', ['action' => 'Attested Internal Estimate', 'auditable_id' => $route->id]);
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))
        ->assertUnprocessable()->assertJsonValidationErrors('estimate');
    $this->assertDatabaseCount('internal_route_estimate_attestations', 1);
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Ready For Dispatch']))
        ->assertUnprocessable();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Planned']))
        ->assertOk()->assertJsonPath('routePlan.status', 'Planned');
    $route->refresh();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Ready For Dispatch']))
        ->assertOk()->assertJsonPath('routePlan.status', 'Ready For Dispatch');
    $route->refresh();
    expect($route->estimate_revision)->toBe($attestation->estimate_revision);
    $this->postJson(route('dispatch.store'), ['reservation_id' => $route->reservation_id])
        ->assertCreated()->assertJsonPath('dispatch.trip_status', 'Pending');
    $this->postJson(route('dispatch.store'), ['reservation_id' => $route->reservation_id])->assertUnprocessable();
    $this->assertDatabaseCount('dispatch', 1);
    expect($route->reservation->fresh()->patient_name)->toBeNull();
    Http::assertNothingSent();
});

it('fails readiness with untrusted numbers and rejects changes that would invalidate Ready evidence', function () {
    $route = internalRouteDraft(internalRouteReservation(), ['status' => 'Planned', 'estimated_distance' => '0.24', 'estimated_time' => 7]);
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Ready For Dispatch']))
        ->assertUnprocessable()->assertJsonValidationErrors('estimate');
    $this->assertDatabaseCount('route_estimate_provenances', 0);
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertOk();
    $route->refresh();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Ready For Dispatch']))->assertOk();
    $this->putJson(route('route-planning.update', $route), internalRouteUpdatePayload($route, ['estimated_time' => 17]))
        ->assertUnprocessable()->assertJsonValidationErrors('estimate');
    expect($route->refresh()->estimated_time)->toBe(7);
    $this->assertDatabaseCount('internal_route_estimate_attestations', 1)->assertDatabaseCount('route_estimate_provenances', 1);
});

it('blocks a historical Ready route from dispatch if its evidence is missing', function () {
    $route = internalRouteDraft(internalRouteReservation(), ['status' => 'Ready For Dispatch', 'estimated_distance' => '0.24', 'estimated_time' => 7]);
    $this->postJson(route('dispatch.store'), ['reservation_id' => $route->reservation_id])
        ->assertUnprocessable()->assertJsonPath('message', 'LOG 1 routes need current verified routing evidence or an attested internal manual estimate before dispatch.');
    $this->assertDatabaseCount('dispatch', 0);
});

it('revalidates current internal route evidence for Assigned to En Route', function (string $change, ?string $message) {
    $reservation = internalRouteReservation();
    $route = internalRouteDraft($reservation, ['status' => 'Planned']);
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertOk();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route->refresh(), ['status' => 'Ready For Dispatch']))
        ->assertOk();
    $dispatchId = $this->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])->assertCreated()->json('dispatch.id');
    $reservation->update(['status' => 'Scheduled']);
    $driver = User::factory()->create(['role' => 'driver']);
    $reservation->driver->update(['user_id' => $driver->id]);
    Dispatch::findOrFail($dispatchId)->update(['trip_status' => 'Assigned', 'accepted_at' => now(), 'accepted_by' => $driver->id]);
    PreTripChecklist::create(['dispatch_id' => $dispatchId, 'vehicle_id' => $reservation->vehicle_id,
        'driver_id' => $reservation->driver_id, 'checked_by' => $driver->id, 'result' => 'passed', 'checked_at' => now()]);

    match ($change) {
        'changed estimate' => $route->update(['estimated_time' => 14]),
        'removed attestation' => InternalRouteEstimateAttestation::query()->delete(),
        'mismatched link' => DB::table('log1_delivery_reservations')->where('reservation_id', $reservation->id)
            ->update(['delivery_id' => 'MR-SYNTHETIC-MISMATCH']),
        'removed link' => DB::table('log1_delivery_reservations')->where('reservation_id', $reservation->id)->delete(),
        'invalid route status' => $route->refresh()->update(['status' => 'Planned']),
        'changed priority' => $reservation->update(['priority' => 'emergency']),
        default => null,
    };

    $url = route('dispatch.transition', $dispatchId);
    $auditCount = AuditLog::query()->count();
    if ($message !== null) {
        $this->postJson($url, ['trip_status' => 'En Route'])->assertUnprocessable()->assertJsonPath('message', $message);
        $this->assertDatabaseHas('dispatch', ['id' => $dispatchId, 'trip_status' => 'Assigned'])
            ->assertDatabaseCount('audit_logs', $auditCount);
        expect($reservation->vehicle->refresh()->status)->toBe('Available')
            ->and($reservation->driver->refresh()->status)->toBe('Available');

        return;
    }

    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->postJson($url, ['trip_status' => 'En Route'])->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->postJson($url, ['trip_status' => 'En Route'])->assertOk()->assertJsonPath('dispatch.trip_status', 'En Route');
    expect($reservation->vehicle->refresh()->status)->toBe('On Trip')
        ->and($reservation->driver->refresh()->status)->toBe('On Duty');
})->with([
    'current' => ['current', null],
    'stale' => ['changed estimate', 'LOG 1 routes need current verified routing evidence or an attested internal manual estimate before dispatch.'],
    'no evidence' => ['removed attestation', 'LOG 1 routes need current verified routing evidence or an attested internal manual estimate before dispatch.'],
    'unlinked' => ['removed link', 'The LOG 1 delivery link or its required routing locations are unavailable.'],
    'mismatched' => ['mismatched link', 'The LOG 1 delivery link or its required routing locations are unavailable.'],
    'no longer ready' => ['invalid route status', 'A Ready For Dispatch LOG 1 route is required before starting the trip.'],
    'emergency cannot use manual evidence' => ['changed priority', 'Emergency LOG 1 routes need current verified routing evidence before dispatch.'],
]);

it('completes a LOG 1 trip with guarded driver transitions and private delivery proof', function (string $backend) {
    config(['filesystems.private_trip_proofs' => $backend]);
    Storage::fake('local');
    Storage::fake('public');
    $reservation = internalRouteReservation();
    $driver = User::factory()->create(['role' => 'driver']);
    $reservation->driver->update(['user_id' => $driver->id]);
    $route = internalRouteDraft($reservation, ['status' => 'Planned']);
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertOk();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route->refresh(), ['status' => 'Ready For Dispatch']))->assertOk();
    $dispatchId = $this->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id])->assertCreated()->json('dispatch.id');
    $duplicate = $this->postJson(route('dispatch.store'), ['reservation_id' => $reservation->id]);
    expect($duplicate->status())->toBeIn([409, 422]);
    $this->assertDatabaseCount('dispatch', 1);

    $deliveryId = DB::table('log1_delivery_reservations')->where('reservation_id', $reservation->id)->value('delivery_id');
    $secret = str_repeat('x', 43);
    config([
        'services.log1.enabled' => true,
        'services.log1.outbound.base_url' => 'https://supply-staging-hims2.hostforgeplatforms.com/api/v1/integrations',
        'services.log1.inbound.keys' => ['lifecycle-test' => ['digest' => hash('sha256', $secret),
            'scopes' => ['transport:read'], 'expires_at' => now()->addHour()->timestamp, 'revoked' => false]],
    ]);
    $statusUrl = 'https://fleet.test/api/v1/integrations/deliveries/'.$deliveryId.'/transport-status';
    $headers = ['X-API-Key' => 'lifecycle-test.'.$secret];
    $this->getJson($statusUrl)->assertUnauthorized();
    config(['services.log1.inbound.keys.lifecycle-test.scopes' => []]);
    $this->getJson($statusUrl, $headers)->assertForbidden();
    config(['services.log1.inbound.keys.lifecycle-test.scopes' => ['transport:read']]);
    $this->getJson($statusUrl, $headers)->assertJsonPath('data.transport_status', 'awaiting_driver')->assertOk();

    $transition = route('dispatch.transition', $dispatchId);
    $accept = route('dispatch.accept', $dispatchId);
    $preTrip = route('dispatch.pre-trip.store');
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))->postJson($accept)->assertForbidden();
    $this->actingAs($driver);
    $reservation->update(['status' => 'Cancelled']);
    $this->postJson($accept)->assertUnprocessable();
    $reservation->update(['status' => 'Approved']);
    $this->postJson($accept)->assertJsonPath('dispatch.trip_status', 'Assigned')->assertOk();
    $this->postJson($accept)->assertUnprocessable();
    $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'Scheduled']);
    $this->postJson($transition, ['trip_status' => 'En Route'])->assertUnprocessable();
    $this->postJson($preTrip, ['dispatch_id' => $dispatchId, 'result' => 'passed', 'checklist_data' => ['cargo_secured' => true]])->assertCreated();
    $this->postJson($preTrip, ['dispatch_id' => $dispatchId, 'result' => 'passed'])->assertConflict();
    $checklist = PreTripChecklist::where('dispatch_id', $dispatchId)->firstOrFail();
    $checklist->update(['result' => 'failed']);
    $this->postJson($transition, ['trip_status' => 'En Route'])->assertUnprocessable();
    $checklist->update(['result' => 'passed']);
    $checklist->update(['driver_id' => null]);
    $this->postJson($transition, ['trip_status' => 'En Route'])->assertUnprocessable();
    $checklist->update(['driver_id' => $reservation->driver_id]);
    $plannedTime = Dispatch::findOrFail($dispatchId)->departure_time;
    $this->postJson($transition, ['trip_status' => 'En Route'])->assertJsonPath('dispatch.trip_status', 'En Route')->assertOk();
    $this->assertDatabaseHas('dispatch', ['id' => $dispatchId, 'departure_time' => $plannedTime]);
    $this->getJson($statusUrl, $headers)->assertJsonPath('data.trip_status', 'En Route')->assertOk()->assertJsonPath('data.started_at', now()->format(DATE_ATOM));
    $this->postJson($transition, ['trip_status' => 'Completed'])->assertUnprocessable();
    $this->travelTo(CarbonImmutable::parse('2026-11-12T00:12:00Z'));
    $this->postJson($transition, ['trip_status' => 'Arrived'])->assertJsonPath('dispatch.trip_status', 'Arrived')->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-11-12T00:13:00Z'));
    $this->postJson($transition, ['trip_status' => 'Completed'])->assertJsonPath('dispatch.trip_status', 'Completed')->assertOk();
    $this->getJson($statusUrl, $headers)->assertJsonPath('data.transport_status', 'completed')->assertOk()
        ->assertJsonPath('data.reservation_status', 'Completed')->assertJsonPath('data.trip_status', 'Completed')
        ->assertJsonPath('data.completed_at', now()->format(DATE_ATOM))->assertJsonPath('data.delivery_proof_status', 'pending');

    $proof = fn () => ['start_odometer' => 100, 'end_odometer' => 101, 'distance' => 1, 'fuel_used' => 0.1,
        'logbook_photo' => UploadedFile::fake()->image('logbook.png'), 'arrival_proof_photo' => UploadedFile::fake()->image('arrival.png')];
    $proofUrl = route('trip-logs.store', $dispatchId);
    $this->post($proofUrl, $proof(), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('delivery_proof_photo');
    if ($backend === 'database') {
        $this->post($proofUrl, [...$proof(), 'delivery_proof_photo' => UploadedFile::fake()->image('large.png')->size(1025)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('delivery_proof_photo');
        AuditLog::creating(function (AuditLog $audit): void {
            if ($audit->action === 'Submitted Trip Log') {
                throw new RuntimeException('Synthetic write failure.');
            }
        });
        $this->post($proofUrl, [...$proof(), 'delivery_proof_photo' => UploadedFile::fake()->image('retry.png')], ['Accept' => 'application/json'])->assertServiceUnavailable();
        $this->assertDatabaseCount('trip_logs', 0)->assertDatabaseCount('private_trip_proofs', 0);
        AuditLog::flushEventListeners();
    }
    $this->post($proofUrl, [...$proof(), 'delivery_proof_photo' => UploadedFile::fake()->image('delivery.png')], ['Accept' => 'application/json'])->assertSuccessful();
    $this->post($proofUrl, [...$proof(), 'delivery_proof_photo' => UploadedFile::fake()->image('delivery.png')], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->assertDatabaseCount('trip_logs', 1);
    $log = TripLog::where('dispatch_id', $dispatchId)->firstOrFail();
    $this->assertDatabaseHas('audit_logs', ['action' => 'Submitted Trip Log', 'auditable_type' => TripLog::class, 'auditable_id' => $log->id]);
    if ($backend === 'database') {
        $this->assertDatabaseCount('private_trip_proofs', 3);
        Storage::disk('local')->assertMissing($log->delivery_proof_photo);
        config(['filesystems.private_trip_proofs' => 'local']);
    } else {
        Storage::disk('local')->assertExists($log->delivery_proof_photo);
    }
    expect(Storage::disk('public')->allFiles())->toBe([]);
    $fileUrl = route('trip-logs.proof', [$log, 'delivery']);
    $this->getJson(route('trip-logs.show', $log))->assertOk()->assertJsonPath('trip_log.proof_urls.delivery_proof_photo', $fileUrl);
    $this->get($fileUrl)->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
    $this->actingAs(User::factory()->create(['role' => 'driver']))->get($fileUrl)->assertForbidden();
    $this->getJson($statusUrl, $headers)->assertJsonPath('data.delivery_id', $deliveryId)->assertOk()
        ->assertJsonPath('data.delivery_proof_status', 'recorded')->assertJsonPath('data.proof_recorded_at', now()->format(DATE_ATOM))
        ->assertDontSee($log->delivery_proof_photo);
    if ($backend === 'database') {
        DB::table('private_trip_proofs')->where('path', $log->delivery_proof_photo)->delete();
        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('data.delivery_proof_status', 'pending');
    }
    config(['services.log1.outbound.base_url' => 'https://supply.djnrmhs.com/api/v1/integrations']);
    $this->getJson($statusUrl, $headers)->assertNotFound();
    Http::assertNothingSent();
})->with(['local', 'database']);

it('denies a Fleet Manager dispatch creation for a Ready LOG 1 route', function () {
    $route = internalRouteDraft(internalRouteReservation(), ['status' => 'Ready For Dispatch']);
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->postJson(route('dispatch.store'), ['reservation_id' => $route->reservation_id])->assertForbidden();
    $this->assertDatabaseCount('dispatch', 0);
});

it('blocks a historical LOG 1 dispatch when only the booking audit remains', function () {
    $reservation = internalRouteReservation(linked: false);
    AuditLogService::log('Reservation Management', 'Created',
        "Created LOG 1 reservation {$reservation->reservation_number}.", $reservation);
    $route = internalRouteDraft($reservation, ['status' => 'Ready For Dispatch', 'estimated_distance' => '0.24', 'estimated_time' => 7]);

    $this->postJson(route('dispatch.store'), ['reservation_id' => $route->reservation_id])
        ->assertUnprocessable()->assertJsonPath('message', 'The LOG 1 delivery link or its required routing locations are unavailable.');
    $this->assertDatabaseCount('dispatch', 0)->assertDatabaseCount('log1_delivery_reservations', 0);
    expect($reservation->refresh()->log1_delivery_identity)->toBeNull();
});

it('keeps internal dispatch labels out of dashboards that use public geocoding', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 08:00', 'Asia/Manila'));
    $internal = internalRouteReservation();
    $ordinary = internalRouteReservation(['request_type' => 'staff_transport'], linked: false);
    foreach ([$internal, $ordinary] as $reservation) {
        Dispatch::create([
            'dispatch_number' => 'SYN-DISPATCH-'.$reservation->id,
            'reservation_id' => $reservation->id, 'dispatch_date' => $reservation->schedule_date,
            'departure_time' => $reservation->schedule_time, 'trip_status' => 'Pending',
        ]);
    }
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));

    $this->getJson(route('dashboard.data'))->assertOk()->assertJsonCount(1, 'map_dispatches')
        ->assertJsonPath('map_dispatches.0.dispatch_number', 'SYN-DISPATCH-'.$ordinary->id);
});

it('allows Fleet Managers to view routes and denies creation and attestation', function () {
    $reservation = internalRouteReservation();
    $route = internalRouteDraft($reservation);
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']));
    $this->getJson(route('route-planning.show', $route))->assertOk()
        ->assertJsonPath('internalRoute.attestation_available', false)->assertJsonPath('internalRoute.review_snapshot', null);
    $this->postJson(route('route-planning.store'), ['reservation_id' => $reservation->id, 'department' => 'Logistics'])->assertForbidden();
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertForbidden();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Planned']))->assertForbidden();
    $this->assertDatabaseCount('internal_route_estimate_attestations', 0);
});

it('rejects ineligible routes without writing manual evidence', function (array $reservationChanges, bool $linked, array $routeChanges) {
    $route = internalRouteDraft(internalRouteReservation($reservationChanges, $linked), $routeChanges);
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertUnprocessable();
    $this->assertDatabaseCount('route_estimate_provenances', 0)->assertDatabaseCount('internal_route_estimate_attestations', 0);
})->with([
    'legacy shipment' => [[], false, []],
    'emergency' => [['priority' => 'emergency'], true, []],
    'unapproved' => [['status' => 'Pending'], true, []],
    'different destination' => [[], true, ['destination' => 'Different ward']],
    'already ready' => [[], true, ['status' => 'Ready For Dispatch']],
]);

it('requires real human input, rejects stale revisions and rolls back on audit failure', function () {
    $route = internalRouteDraft(internalRouteReservation());
    $payload = internalAttestationPayload($route);
    $url = route('route-planning.internal-estimate', $route);
    $this->postJson($url, [...$payload, 'estimated_distance' => 0, 'measurement_method' => 'provider_verified',
        'verification_notes' => 'short', 'same_campus_confirmed' => false])
        ->assertUnprocessable()->assertJsonValidationErrors(['estimated_distance', 'measurement_method', 'verification_notes', 'same_campus_confirmed']);
    $this->postJson($url, [...$payload, 'expected_estimate_revision' => 5])->assertConflict();
    AuditLog::creating(fn (AuditLog $log) => $log->action === 'Attested Internal Estimate' ? false : null);
    $this->postJson($url, $payload)->assertInternalServerError()
        ->assertJsonPath('message', 'The manual estimate could not be saved.');
    expect($route->refresh()->estimate_revision)->toBe(0)
        ->and($route->estimated_distance)->toBeNull()->and($route->estimated_time)->toBeNull();
    $this->assertDatabaseCount('route_estimate_provenances', 0)->assertDatabaseCount('internal_route_estimate_attestations', 0);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'Attested Internal Estimate', 'auditable_id' => $route->id]);
});

it('invalidates a manual attestation when saved stop evidence changes', function () {
    $route = internalRouteDraft(internalRouteReservation(), ['status' => 'Planned']);
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertOk();
    $route->refresh();
    $this->putJson(route('route-planning.update', $route), internalRouteUpdatePayload($route, [
        'stops' => [['location' => 'Synthetic service corridor']],
    ]))->assertOk();
    $route->refresh();
    $this->getJson(route('route-planning.show', $route))->assertOk()->assertJsonPath('internalRoute.attestation', null);
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, [
        'status' => 'Ready For Dispatch', 'stops' => [['location' => 'Synthetic service corridor']],
    ]))->assertUnprocessable()->assertJsonValidationErrors('estimate');
    expect(RouteEstimateProvenance::sole()->verification_status)->toBe('superseded');
});

it('rejects the first attestation when a stop was changed after the dispatcher reviewed revision zero', function () {
    config(['services.route_estimates.provenance_recording_enabled' => false]);
    $route = internalRouteDraft(internalRouteReservation());
    $reviewed = internalAttestationPayload($route);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->putJson(route('route-planning.update', $route), internalRouteUpdatePayload($route, [
        'stops' => [['location' => 'Synthetic changed service corridor']],
    ]))->assertOk();

    $this->postJson(route('route-planning.internal-estimate', $route), $reviewed)->assertConflict();
    $this->assertDatabaseCount('internal_route_estimate_attestations', 0);
    expect($route->refresh()->estimated_distance)->toBeNull();
});

it('refuses a stale signed review even when the stored revision number still matches', function () {
    $route = internalRouteDraft(internalRouteReservation());
    $reviewed = internalAttestationPayload($route);
    $route->stops()->create(['stop_order' => 1, 'location' => 'Synthetic changed service corridor']);
    $this->postJson(route('route-planning.internal-estimate', $route), $reviewed)->assertConflict();
    $this->assertDatabaseCount('internal_route_estimate_attestations', 0)->assertDatabaseCount('route_estimate_provenances', 0);
});

it('blocks readiness and direct dispatch after a known LOG 1 delivery link is removed', function () {
    $route = internalRouteDraft(internalRouteReservation(), ['status' => 'Planned']);
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertOk();
    $route->refresh();
    DB::table('log1_delivery_reservations')->where('reservation_id', $route->reservation_id)->delete();

    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Ready For Dispatch']))
        ->assertUnprocessable();
    $route->update(['status' => 'Ready For Dispatch']);
    $this->postJson(route('dispatch.store'), ['reservation_id' => $route->reservation_id])->assertUnprocessable();
    $this->assertDatabaseCount('dispatch', 0);
});

it('refuses to roll back storage containing attestation evidence', function () {
    $route = internalRouteDraft(internalRouteReservation());
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertOk();
    $migration = require database_path('migrations/2026_12_01_124844_create_internal_route_estimate_attestations_table.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('internal_route_estimate_attestations', 1);
});

it('holds an existing attestation until missing constraints are restored in place', function () {
    $route = internalRouteDraft(internalRouteReservation());
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertOk();
    $attestation = InternalRouteEstimateAttestation::sole();
    $service = app(InternalRouteEstimateAttestationService::class);
    DB::connection()->getSchemaBuilder()->table('internal_route_estimate_attestations', fn ($table) => $table->dropUnique('ir_att_provenance_uq'));

    expect($service->currentAttestation($route->fresh()))->toBeNull();
    $migration = require database_path('migrations/2026_12_01_124844_create_internal_route_estimate_attestations_table.php');
    $migration->up();

    expect($service->currentAttestation($route->fresh())->is($attestation))->toBeTrue();
    $this->assertDatabaseCount('internal_route_estimate_attestations', 1)
        ->assertDatabaseHas('audit_logs', ['action' => 'Attested Internal Estimate', 'auditable_id' => $route->id]);
});

it('backfills existing LOG 1 bookings and refuses to remove their durable identities', function () {
    $reservation = internalRouteReservation();
    $identity = $reservation->log1_delivery_identity;
    DB::table('reservations')->where('id', $reservation->id)->update(['log1_delivery_identity' => null]);
    $migration = require database_path('migrations/2026_12_01_141130_add_log1_delivery_identity_to_reservations_table.php');
    $migration->up();
    expect($reservation->refresh()->log1_delivery_identity)->toBe($identity);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
});

it('fails closed before any attestation when the LOG 1 mapping table is missing', function () {
    $route = internalRouteDraft(internalRouteReservation(), ['status' => 'Ready For Dispatch', 'estimated_distance' => '0.24', 'estimated_time' => 7]);
    DB::connection()->getSchemaBuilder()->drop('log1_delivery_reservations');
    $this->getJson(route('route-planning.show', $route))->assertOk()->assertJsonPath('routePlan.internal_route_only', true);
    $this->postJson(route('dispatch.store'), ['reservation_id' => $route->reservation_id])->assertUnprocessable();
    $this->assertDatabaseCount('dispatch', 0);
});

it('uses the selected LOG 1 receiving point and Logistics department for duplicates', function () {
    $source = internalRouteDraft(internalRouteReservation(linked: false), ['department' => 'Operations']);
    $source->stops()->create(['stop_order' => 1, 'location' => 'Synthetic Ordinary Stop']);
    $target = internalRouteReservation();

    $this->postJson(route('route-planning.duplicate', $source), ['reservation_id' => $target->id])
        ->assertCreated()
        ->assertJsonPath('routePlan.status', 'Draft')
        ->assertJsonPath('routePlan.internal_route_only', true)
        ->assertJsonPath('routePlan.destination', 'Synthetic Main Building, 3rd Floor, Ward')
        ->assertJsonPath('routePlan.department', 'Logistics')
        ->assertJsonCount(0, 'routePlan.stops');

    $ordinary = internalRouteReservation(['destination' => 'Synthetic Ordinary Destination'], linked: false);
    $this->postJson(route('route-planning.duplicate', $source), ['reservation_id' => $ordinary->id])
        ->assertCreated()->assertJsonPath('routePlan.internal_route_only', false)
        ->assertJsonPath('routePlan.stops.0.location', 'Synthetic Ordinary Stop');
});

it('does not copy internal routing details from the source into an ordinary duplicate', function () {
    $source = internalRouteDraft(internalRouteReservation(['priority' => 'emergency']), [
        'optimization_strategy' => 'TomTom Traffic-Aware Fastest', 'notes' => 'Synthetic Ward routing notes',
    ]);
    $this->seed(HospitalFacilitySeeder::class);
    $coordinates = internalApprovedCoordinates($source);
    $source->update(['origin_latitude' => $coordinates[0]['latitude'], 'origin_longitude' => $coordinates[0]['longitude']]);
    $source->stops()->create(['stop_order' => 1, 'location' => 'Synthetic Ward Corridor', ...$coordinates[1]]);
    $target = internalRouteReservation([
        'pickup_location' => 'Synthetic External Pickup', 'destination' => 'Synthetic External Destination',
    ], linked: false);

    $this->postJson(route('route-planning.duplicate', $source), ['reservation_id' => $target->id])->assertCreated()
        ->assertJsonPath('routePlan.internal_route_only', false)
        ->assertJsonPath('routePlan.origin', 'Synthetic External Pickup')
        ->assertJsonPath('routePlan.destination', 'Synthetic External Destination')
        ->assertJsonPath('routePlan.origin_latitude', null)
        ->assertJsonPath('routePlan.optimization_strategy', null)
        ->assertJsonPath('routePlan.estimated_time', null)
        ->assertJsonPath('routePlan.notes', null)
        ->assertJsonCount(0, 'routePlan.stops')->assertDontSee('Synthetic Ward');
    expect($source->stops()->count())->toBe(1);
    $this->assertDatabaseCount('route_estimate_provenances', 0)->assertDatabaseCount('internal_route_estimate_attestations', 0);
});

it('keeps Emergency LOG 1 routing internal and requires verified optimization rather than a manual attestation', function () {
    $route = internalRouteDraft(internalRouteReservation(['priority' => 'emergency']), ['status' => 'Planned']);
    $this->seed(HospitalFacilitySeeder::class);
    $coordinates = internalApprovedCoordinates($route);
    $this->getJson(route('route-planning.show', $route))->assertOk()
        ->assertJsonPath('routePlan.internal_route_only', true)
        ->assertJsonPath('internalRoute.manual_estimate_allowed', false)
        ->assertJsonPath('internalRoute.attestation_available', false);
    $this->postJson(route('route-planning.traffic-route'), ['reservation_id' => $route->reservation_id, 'coordinates' => $coordinates])
        ->assertUnprocessable()->assertJsonPath('code', 'ROUTE_INTERNAL_COORDINATES_UNTRUSTED');
    $this->postJson(route('route-planning.internal-estimate', $route), internalAttestationPayload($route))->assertUnprocessable();
    $this->postJson(route('route-planning.transition', $route), internalRouteUpdatePayload($route, ['status' => 'Ready For Dispatch']))
        ->assertUnprocessable();
    expect($route->refresh()->status)->toBe('Planned');
    Http::assertNothingSent();
});

it('rejects unrelated provider coordinates before calling the provider', function () {
    foreach (['planned_departure_enabled', 'planned_proof_issuance_enabled', 'planned_apply_enabled', 'planned_save_enabled'] as $gate) {
        config(['services.tomtom.'.$gate => true]);
    }
    config(['services.route_estimates.provenance_recording_enabled' => true, 'services.tomtom.key' => 'synthetic-test-key']);
    $this->seed(HospitalFacilitySeeder::class);
    $route = internalRouteDraft(internalRouteReservation(), ['status' => 'Planned']);
    $coordinates = array_reverse(internalApprovedCoordinates($route));
    Http::fake(['api.tomtom.com/*' => Http::response([], 503)]);

    $this->postJson(route('route-planning.traffic-route'), [
        'departure_mode' => 'planned', 'coordinates' => $coordinates, 'reservation_id' => $route->reservation_id,
        'route_id' => $route->id, 'expected_estimate_revision' => $route->estimate_revision, 'intended_operation' => 'transition',
        'target_status' => 'Ready For Dispatch', 'stop_labels' => [],
    ])->assertUnprocessable()->assertJsonPath('code', 'ROUTE_INTERNAL_COORDINATES_UNTRUSTED');
    Http::assertNothingSent();
});

it('accepts verified planned provider evidence in the same Ready transition', function (string $priority, string $targetStatus) {
    foreach (['planned_departure_enabled', 'planned_proof_issuance_enabled', 'planned_apply_enabled', 'planned_save_enabled'] as $gate) {
        config(['services.tomtom.'.$gate => true]);
    }
    config(['services.route_estimates.provenance_recording_enabled' => true, 'services.tomtom.key' => 'synthetic-test-key']);
    $route = internalRouteDraft(internalRouteReservation(['priority' => $priority]), ['status' => 'Planned']);
    $this->seed(HospitalFacilitySeeder::class);
    $coordinates = internalApprovedCoordinates($route);
    Http::fake(['api.tomtom.com/*' => Http::response([
        'routes' => [['summary' => ['lengthInMeters' => 12345.67, 'travelTimeInSeconds' => 905.5], 'legs' => [['points' => $coordinates]]]],
    ])]);
    $proof = $this->postJson(route('route-planning.traffic-route'), [
        'departure_mode' => 'planned', 'coordinates' => $coordinates, 'reservation_id' => $route->reservation_id,
        'route_id' => $route->id, 'expected_estimate_revision' => $route->estimate_revision, 'intended_operation' => 'transition',
        'target_status' => $targetStatus, 'stop_labels' => [],
    ])->assertOk()->assertJsonPath('save_eligible', true)->json('optimization_proof');
    $payload = internalRouteUpdatePayload($route, [
        'status' => $targetStatus, 'departure_mode' => 'planned', 'planned_stop_order' => [],
        'optimization_applied' => true, 'optimization_proof' => $proof, 'optimization_strategy' => 'TomTom Traffic-Aware Fastest',
        'origin_latitude' => $coordinates[0]['latitude'], 'origin_longitude' => $coordinates[0]['longitude'],
        'destination_latitude' => $coordinates[1]['latitude'], 'destination_longitude' => $coordinates[1]['longitude'],
        'estimated_distance' => '12.35', 'estimated_time' => 16,
    ]);
    $mappings = config('services.log1.internal_route_facilities');
    config(['services.log1.internal_route_facilities' => []]);
    $this->postJson(route('route-planning.transition', $route), $payload)
        ->assertUnprocessable()->assertJsonPath('code', 'ROUTE_INTERNAL_COORDINATES_UNTRUSTED');
    $this->assertDatabaseCount('route_estimate_provenances', 0);
    config(['services.log1.internal_route_facilities' => $mappings]);
    $this->postJson(route('route-planning.transition', $route), $payload)
        ->assertOk()->assertJsonPath('routePlan.status', 'Ready For Dispatch')->assertJsonPath('estimateProvenance.status', 'current_planned');
    $this->assertDatabaseCount('internal_route_estimate_attestations', 0);
})->with([['urgent', 'Ready For Dispatch'], ['emergency', 'Planned']]);
