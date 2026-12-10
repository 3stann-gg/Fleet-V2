<?php

use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleLocation;
use App\Services\DispatchRecommendationService;
use App\Services\GeminiDispatchExplanationService;
use App\Services\TomTomRoutingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;

/*
 * Phase 2A: rule-based dispatch recommendation. All fixtures are synthetic; TomTom and
 * Gemini are replaced by test doubles and no external request is made.
 */

const P2A_PICKUP = [14.5995, 120.9842];

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 10, 22, 8, 0, 0, config('app.timezone')));
    RateLimiter::clear('dispatch-recommendations');
});

afterEach(function () {
    Carbon::setTestNow();
});

function p2aEnable(bool $traffic = false): void
{
    config([
        'services.dispatch_recommendations.enabled' => true,
        'services.dispatch_recommendations.traffic_eta_enabled' => $traffic,
    ]);
}

function p2aUser(string $role = 'dispatcher'): User
{
    return User::factory()->create(['role' => $role, 'department' => 'Operations']);
}

function p2aVehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('P2A-####'),
        'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1',
        'department' => 'Operations',
        'brand' => 'Phase',
        'model' => 'TwoA',
        'capacity' => 4,
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'tank_capacity' => 50,
        'current_fuel' => 35,
        'current_odometer' => 100,
        'transmission_type' => 'automatic',
        'insurance_expiry' => '2027-10-22',
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $attributes));
}

function p2aDriver(Vehicle $vehicle, array $attributes = []): Driver
{
    $driver = Driver::query()->create(array_merge([
        'first_name' => 'Phase',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P2A-LIC-####'),
        'license_class' => 'Professional',
        'clutch_authorization' => 'MT',
        'license_expiry' => '2027-10-22',
        'contact_number' => '09170000000',
        'email' => fake()->unique()->safeEmail(),
        'assigned_vehicle_id' => $vehicle->id,
        'status' => 'Available',
    ], $attributes));
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create([
        'driver_id' => $driver->id,
        'vehicle_type' => $vehicle->vehicle_type,
    ]);

    return $driver;
}

function p2aReservation(Vehicle $vehicle, Driver $driver, array $attributes = [], array $routeAttributes = []): Reservation
{
    $reservation = Reservation::query()->create(array_merge([
        'reservation_number' => fake()->unique()->bothify('P2A-RSV-####'),
        'patient_name' => 'Synthetic Patient Alpha',
        'request_type' => 'Administrative Trip',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'pickup_location' => 'Hospital',
        'destination' => 'Clinic',
        'schedule_date' => '2026-10-24',
        'schedule_time' => '09:00:00',
        'priority' => 'Normal',
        'status' => 'Approved',
    ], $attributes));

    RoutePlan::query()->create(array_merge([
        'route_number' => fake()->unique()->bothify('P2A-ROUTE-####'),
        'reservation_id' => $reservation->id,
        'origin' => 'Hospital',
        'destination' => 'Clinic',
        'priority' => 'Normal',
        'department' => 'Operations',
        'status' => 'Ready For Dispatch',
        'departure_date' => $reservation->schedule_date->toDateString(),
        'departure_time' => $reservation->schedule_time,
        'estimated_distance' => 10,
        'origin_latitude' => P2A_PICKUP[0],
        'origin_longitude' => P2A_PICKUP[1],
    ], $routeAttributes));

    return $reservation->fresh();
}

function p2aLocation(Vehicle $vehicle, int $ageSeconds, float $kmNorth = 0.0): VehicleLocation
{
    return VehicleLocation::query()->create([
        'vehicle_id' => $vehicle->id,
        'latitude' => P2A_PICKUP[0] + ($kmNorth / 111.2),
        'longitude' => P2A_PICKUP[1],
        'recorded_at' => now()->subSeconds($ageSeconds),
    ]);
}

/** @return array<string, mixed> */
function p2aRecommend(Reservation $reservation, ?User $user = null): array
{
    return test()->actingAs($user ?? p2aUser())
        ->getJson(route('dispatch.recommendation', $reservation))
        ->assertOk()
        ->json();
}

/** @return array<string, mixed>|null */
function p2aPair(array $candidates, Vehicle $vehicle, Driver $driver): ?array
{
    return collect($candidates)->first(
        fn (array $candidate): bool => $candidate['vehicle_id'] === $vehicle->id && $candidate['driver_id'] === $driver->id
    );
}

/** @return array<string, mixed> */
function p2aFactor(array $candidate, string $key): array
{
    return collect($candidate['factors'])->firstWhere('key', $key);
}

/* -------------------------------------------------------------------------
 | Feature flag and authorization
 * ---------------------------------------------------------------------- */

it('is disabled by default and returns not found to an authorized dispatcher', function () {
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    expect(config('services.dispatch_recommendations.enabled'))->toBeFalse()
        ->and(config('services.dispatch_recommendations.traffic_eta_enabled'))->toBeFalse();

    $this->actingAs(p2aUser())
        ->getJson(route('dispatch.recommendation', $reservation))
        ->assertNotFound();
    expect(AuditLog::query()->where('action', 'Recommendation Generated')->exists())->toBeFalse();
});

it('hides the recommendation panel and script while disabled', function () {
    $this->actingAs(p2aUser())->get(route('dispatch'))
        ->assertOk()
        ->assertDontSee('id="dispatchRecommendation"', false)
        ->assertDontSee('dispatch-recommendation.js')
        ->assertDontSee('id="dispatchAiRecommendation"', false)
        ->assertDontSee('id="dispatchAiGemini"', false);
});

it('renders manual reassignment review without recommendation or Gemini markup', function (bool $enabled) {
    if ($enabled) {
        p2aEnable();
    }

    $this->actingAs(p2aUser())->get(route('dispatch'))
        ->assertOk()
        ->assertSee('id="reassignmentReviewModal"', false)
        ->assertSee('id="reviewNewDriver"', false)
        ->assertSee('id="reviewReason"', false)
        ->assertSee('id="btnApproveReassignment"', false)
        ->assertSee('id="btnRejectReassignment"', false)
        ->assertSee('id="reviewPairsLoading"', false)
        ->assertSee('dispatch-reassignment-review.js')
        ->assertDontSee('Gemini')
        ->assertDontSee('id="reviewAiRecommendation"', false)
        ->assertDontSee('applyReviewAiRecommendation')
        ->assertDontSee('AI Vehicle &amp; Driver Recommendation', false);

    expect(Route::has('dispatch.reassignments.recommendation'))->toBeFalse()
        ->and(Route::has('dispatch.reassignments.approve'))->toBeTrue()
        ->and(Route::has('dispatch.reassignments.available-pairs'))->toBeTrue();
})->with(['disabled' => false, 'enabled' => true]);

it('shows the rule-based panel to a dispatcher when enabled', function () {
    p2aEnable();

    $this->actingAs(p2aUser())->get(route('dispatch'))
        ->assertOk()
        ->assertSee('id="dispatchRecommendation"', false)
        ->assertSee('dispatch-recommendation.js')
        ->assertSee('Dispatch Recommendation')
        ->assertSee('Rule-based recommendation')
        ->assertSee('Select Recommended Candidate')
        ->assertSee('Manual Selection')
        ->assertDontSee('id="dispatchAiGemini"', false);

    $panel = file_get_contents(resource_path('views/components/dispatch/add-dispatch-modal.blade.php'));
    expect($panel)->not->toContain('Gemini')
        ->and($panel)->not->toContain('AI Dispatch')
        ->and($panel)->not->toContain('dispatchAi')
        ->and($panel)->toContain('Suitability score');
});

it('hides the panel from roles that cannot create dispatches', function () {
    p2aEnable();

    $this->actingAs(p2aUser('fleet_manager'))->get(route('dispatch'))
        ->assertOk()
        ->assertDontSee('id="dispatchRecommendation"', false);
});

it('requires authentication', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $this->getJson(route('dispatch.recommendation', $reservation))->assertUnauthorized();
});

it('denies :dataset access to recommendations', function (string $role) {
    p2aEnable();
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $this->actingAs(p2aUser($role))
        ->getJson(route('dispatch.recommendation', $reservation))
        ->assertForbidden();
})->with(['fleet_manager', 'it_admin', 'maintenance', 'department_head', 'driver']);

it('reads the flag on every request rather than when routes are registered', function () {
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));
    $dispatcher = p2aUser();

    $this->actingAs($dispatcher)->getJson(route('dispatch.recommendation', $reservation))->assertNotFound();
    p2aEnable();
    $this->actingAs($dispatcher)->getJson(route('dispatch.recommendation', $reservation))->assertOk();
    config(['services.dispatch_recommendations.enabled' => false]);
    $this->actingAs($dispatcher)->getJson(route('dispatch.recommendation', $reservation))->assertNotFound();
});

it('rejects non-numeric reservation identifiers', function () {
    p2aEnable();

    $this->actingAs(p2aUser())->getJson('/dispatch/recommendation/abc')->assertNotFound();
});

it('throttles recommendation generation per user', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));
    $dispatcher = p2aUser();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($dispatcher)->getJson(route('dispatch.recommendation', $reservation))->assertOk();
    }

    $this->actingAs($dispatcher)->getJson(route('dispatch.recommendation', $reservation))->assertTooManyRequests();
    $this->actingAs(p2aUser())->getJson(route('dispatch.recommendation', $reservation))->assertOk();
});

it('exposes no assignment-writing recommendation route', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver);
    $other = p2aVehicle();
    $otherDriver = p2aDriver($other);

    expect(Route::has('reservation.apply-dispatch-recommendation'))->toBeFalse()
        ->and(Route::has('dispatch.reassignments.recommendation'))->toBeFalse()
        ->and(Route::getRoutes()->getByName('dispatch.recommendation')->methods())->toBe(['GET', 'HEAD']);

    $this->actingAs(p2aUser())
        ->postJson(route('dispatch.recommendation', $reservation), ['vehicle_id' => $other->id, 'driver_id' => $otherDriver->id])
        ->assertStatus(405);
    $this->actingAs(p2aUser())
        ->postJson("/reservation/{$reservation->id}/apply-dispatch-recommendation", ['vehicle_id' => $other->id, 'driver_id' => $otherDriver->id])
        ->assertNotFound();

    expect($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($driver->id);
});

it('refuses reservations that are not ready for dispatch: :dataset', function (string $case) {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver, $case === 'pending' ? ['status' => 'Pending'] : []);

    match ($case) {
        'route plan draft' => $reservation->routePlan->update(['status' => 'Draft']),
        'archived' => $reservation->update(['archived_at' => now()]),
        'already dispatched' => Dispatch::query()->create([
            'dispatch_number' => 'P2A-DSP-0001',
            'reservation_id' => $reservation->id,
            'dispatch_date' => '2026-10-24',
            'departure_time' => '09:00:00',
            'trip_status' => 'Pending',
        ]),
        default => null,
    };

    $this->actingAs(p2aUser())
        ->getJson(route('dispatch.recommendation', $reservation))
        ->assertUnprocessable()
        ->assertJsonPath('success', false);
})->with(['pending', 'route plan draft', 'archived', 'already dispatched']);

/* -------------------------------------------------------------------------
 | Phase 1B eligibility remains the authority
 * ---------------------------------------------------------------------- */

it('ranks only pairs the candidate comparison marks selectable', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $expiredDriver = p2aDriver(p2aVehicle(['status' => 'Maintenance']), ['license_expiry' => '2026-09-30']);
    p2aDriver(p2aVehicle(), ['status' => 'Unavailable']);
    $reservation = p2aReservation($vehicle, $driver);
    $dispatcher = p2aUser();

    $data = p2aRecommend($reservation, $dispatcher);
    $comparison = $this->actingAs($dispatcher)->getJson(route('dispatch.candidate-vehicles', $reservation))->json('candidates');
    $selectable = collect($comparison)->where('pair_selectable', true);

    expect($data['eligible_count'])->toBe($selectable->count())
        ->and($data['evaluated_pair_count'])->toBe(count($comparison))
        ->and($data['excluded_count'])->toBe(count($comparison) - $selectable->count())
        ->and(collect($data['candidates'])->pluck('driver_id'))->not->toContain($expiredDriver->id);

    foreach ($data['candidates'] as $candidate) {
        expect(collect($comparison)->first(
            fn (array $pair): bool => $pair['vehicle_id'] === $candidate['vehicle_id'] && $pair['driver_id'] === $candidate['driver_id']
        )['pair_selectable'])->toBeTrue();
    }
});

it('never recommends an ineligible pair even when it would score highest', function () {
    p2aEnable();
    $assignedVehicle = p2aVehicle(['current_fuel' => 50]);
    $expiredDriver = p2aDriver($assignedVehicle, ['license_expiry' => '2026-09-30']);
    p2aLocation($assignedVehicle, 10);
    $maintenanceVehicle = p2aVehicle(['status' => 'Maintenance', 'current_fuel' => 50]);
    p2aLocation($maintenanceVehicle, 10);
    $farVehicle = p2aVehicle(['current_fuel' => 5]);
    $eligibleDriver = p2aDriver($farVehicle);
    $reservation = p2aReservation($assignedVehicle, $expiredDriver);

    $data = p2aRecommend($reservation);

    expect($data['recommended']['driver_id'])->toBe($eligibleDriver->id)
        ->and(collect($data['candidates'])->pluck('driver_id')->unique()->values()->all())->toBe([$eligibleDriver->id])
        ->and(collect($data['candidates'])->pluck('vehicle_id'))->not->toContain($maintenanceVehicle->id);
});

it('returns an honest empty result when no pair is eligible', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle, ['license_expiry' => '2026-09-30']));

    $data = p2aRecommend($reservation);

    expect($data['success'])->toBeTrue()
        ->and($data['recommended'])->toBeNull()
        ->and($data['candidates'])->toBe([])
        ->and($data['eligible_count'])->toBe(0)
        ->and($data['message'])->toStartWith('No vehicle and driver pair currently meets the mandatory dispatch requirements.');
});

it('excludes a driver with a conflicting reservation', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $busyDriver = p2aDriver($vehicle);
    $otherVehicle = p2aVehicle();
    $freeDriver = p2aDriver($otherVehicle);
    p2aReservation($otherVehicle, $busyDriver, ['schedule_time' => '09:30:00']);
    $reservation = p2aReservation($vehicle, $busyDriver);

    $data = p2aRecommend($reservation);

    expect(collect($data['candidates'])->pluck('driver_id')->unique()->values()->all())->toBe([$freeDriver->id]);
});

it('excludes drivers that fail license, qualification or availability rules: :dataset', function (string $case) {
    p2aEnable();
    $vehicle = p2aVehicle();
    $goodDriver = p2aDriver($vehicle);
    $badVehicle = p2aVehicle();
    $badDriver = p2aDriver($badVehicle, match ($case) {
        'license expires before the trip' => ['license_expiry' => '2026-10-23'],
        'driver unavailable' => ['status' => 'On Leave'],
        default => [],
    });
    match ($case) {
        'missing DL code' => $badDriver->licenseCodes()->delete(),
        'not qualified' => DriverVehicleQualification::query()->where('driver_id', $badDriver->id)->delete(),
        default => null,
    };
    $reservation = p2aReservation($vehicle, $goodDriver);

    $data = p2aRecommend($reservation);

    expect(collect($data['candidates'])->pluck('driver_id'))->not->toContain($badDriver->id)
        ->and($data['recommended']['driver_id'])->toBe($goodDriver->id);
})->with(['license expires before the trip', 'driver unavailable', 'missing DL code', 'not qualified']);

it('keeps license advisories separate from exclusions', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle, ['license_expiry' => '2026-11-15']);
    $reservation = p2aReservation($vehicle, $driver);

    $data = p2aRecommend($reservation);

    expect($data['recommended']['driver_id'])->toBe($driver->id)
        ->and(implode(' ', $data['recommended']['advisories']))->toContain('Expiring within 30 days');
});

/* -------------------------------------------------------------------------
 | Scoring
 * ---------------------------------------------------------------------- */

it('documents a rule-based score out of sixty that is not a probability', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $data = p2aRecommend($reservation);
    $recommended = $data['recommended'];
    $encoded = strtolower(json_encode($data));

    expect($data['algorithm']['type'])->toBe('rule_based')
        ->and($data['algorithm']['version'])->toBe(DispatchRecommendationService::ALGORITHM_VERSION)
        ->and($data['algorithm']['max_score'])->toBe(60)
        ->and(collect($data['algorithm']['factors'])->sum('max_points'))->toBe(60)
        ->and($recommended['score'])->toBe(collect($recommended['factors'])->sum('points'))
        ->and($recommended['max_score'])->toBe(60)
        ->and($data['notice'])->toContain('not a probability')
        ->and($encoded)->not->toContain('confidence')
        ->and($encoded)->not->toContain('accuracy')
        ->and($encoded)->not->toContain('"probability"')
        ->and($encoded)->not->toContain('machine learning');
});

it('scores proximity from a current GPS position as straight-line distance', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    p2aLocation($vehicle, 30, 2.0);
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $proximity = p2aFactor(p2aRecommend($reservation)['recommended'], 'proximity');

    expect($proximity['status'])->toBe('scored')
        ->and($proximity['points'])->toBe(14)
        ->and($proximity['detail'])->toContain('straight-line distance')
        ->and($proximity['detail'])->toContain('not road distance');
});

it('does not present stale GPS as the current location', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    p2aLocation($vehicle, 600);
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $recommended = p2aRecommend($reservation)['recommended'];
    $proximity = p2aFactor($recommended, 'proximity');

    expect($proximity['status'])->toBe('unavailable')
        ->and($proximity['points'])->toBe(0)
        ->and($proximity['detail'])->toContain('not treated as the current location')
        ->and($recommended['data_gaps'])->toContain('Distance to pickup');
});

it('discloses missing GPS, future GPS and missing pickup coordinates: :dataset', function (string $case) {
    p2aEnable();
    $vehicle = p2aVehicle();
    match ($case) {
        'future GPS' => p2aLocation($vehicle, -3600),
        'missing pickup coordinates' => p2aLocation($vehicle, 10),
        default => null,
    };
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle), [], $case === 'missing pickup coordinates'
        ? ['origin_latitude' => null, 'origin_longitude' => null]
        : []);

    $proximity = p2aFactor(p2aRecommend($reservation)['recommended'], 'proximity');

    expect($proximity['status'])->toBe('unavailable')
        ->and($proximity['points'])->toBe(0)
        ->and($proximity['detail'])->toContain(match ($case) {
            'future GPS' => 'in the future',
            'missing pickup coordinates' => 'Pickup coordinates are not recorded',
            default => 'No GPS position',
        });
})->with(['missing GPS', 'future GPS', 'missing pickup coordinates']);

it('scores fuel for liquid-fuel vehicles and battery for electric vehicles', function () {
    p2aEnable();
    $gasoline = p2aVehicle(['current_fuel' => 35]);
    $electric = p2aVehicle([
        'powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'tank_capacity' => null, 'current_fuel' => 0,
        'battery_level_percent' => 80, 'estimated_range_km' => 200,
    ]);
    $gasolineDriver = p2aDriver($gasoline);
    $electricDriver = p2aDriver($electric);
    $reservation = p2aReservation($gasoline, $gasolineDriver);

    $candidates = p2aRecommend($reservation)['candidates'];
    $gasolineEnergy = p2aFactor(p2aPair($candidates, $gasoline, $gasolineDriver), 'energy');
    $electricEnergy = p2aFactor(p2aPair($candidates, $electric, $electricDriver), 'energy');

    expect($gasolineEnergy)->toMatchArray(['status' => 'scored', 'points' => 8])
        ->and($gasolineEnergy['detail'])->toContain('Fuel level is about 70%')
        ->and($electricEnergy)->toMatchArray(['status' => 'scored', 'points' => 10])
        ->and($electricEnergy['detail'])->toContain('Battery level is about 80%');
});

it('discloses missing energy data instead of inventing a level: :dataset', function (string $case) {
    p2aEnable();
    $vehicle = p2aVehicle($case === 'electric without battery level'
        ? ['powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'tank_capacity' => null, 'current_fuel' => 0, 'battery_level_percent' => null, 'estimated_range_km' => 200]
        : ['tank_capacity' => null]);
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver);

    $pair = p2aPair(p2aRecommend($reservation)['candidates'], $vehicle, $driver);

    expect($pair)->not->toBeNull()
        ->and(p2aFactor($pair, 'energy'))->toMatchArray(['status' => 'unavailable', 'points' => 0])
        ->and($pair['data_gaps'])->toContain('Energy level');
})->with(['gasoline without fuel level', 'electric without battery level']);

it('reports plug-in hybrid fuel without inventing a combined range', function () {
    p2aEnable();
    $vehicle = p2aVehicle(['powertrain_type' => 'plug_in_hybrid', 'current_fuel' => 40, 'battery_level_percent' => 20]);
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $energy = p2aFactor(p2aRecommend($reservation)['recommended'], 'energy');

    expect($energy)->toMatchArray(['status' => 'scored', 'points' => 10])
        ->and($energy['detail'])->toContain('Fuel level is about 80%')
        ->and($energy['detail'])->toContain('not combined into a range');
});

it('does not award maintenance points when the schedule is unknown', function () {
    p2aEnable();
    $unknown = p2aVehicle();
    $serviced = p2aVehicle();
    Maintenance::query()->create([
        'maintenance_number' => 'P2A-MNT-001', 'vehicle_id' => $serviced->id, 'request_type' => 'Normal',
        'maintenance_type' => 'Preventive Maintenance', 'description' => 'Synthetic completed service',
        'maintenance_date' => '2026-10-01', 'priority' => 'Normal', 'status' => 'Completed', 'cost' => 0,
        'completion_date' => '2026-10-01', 'next_schedule' => '2027-01-20',
    ]);
    $unknownDriver = p2aDriver($unknown);
    $servicedDriver = p2aDriver($serviced);
    $reservation = p2aReservation($unknown, $unknownDriver);

    $candidates = p2aRecommend($reservation)['candidates'];

    expect(p2aFactor(p2aPair($candidates, $unknown, $unknownDriver), 'maintenance'))->toMatchArray(['status' => 'unavailable', 'points' => 0])
        ->and(p2aFactor(p2aPair($candidates, $serviced, $servicedDriver), 'maintenance'))->toMatchArray(['status' => 'scored', 'points' => 5]);
});

it('awards assignment points only for the approved reservation pair', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $otherVehicle = p2aVehicle();
    $otherDriver = p2aDriver($otherVehicle);
    $reservation = p2aReservation($vehicle, $driver);

    $candidates = p2aRecommend($reservation)['candidates'];

    expect(p2aFactor(p2aPair($candidates, $vehicle, $driver), 'assigned_fit')['points'])->toBe(10)
        ->and(p2aPair($candidates, $vehicle, $driver)['is_current_assignment'])->toBeTrue()
        ->and(p2aFactor(p2aPair($candidates, $vehicle, $otherDriver), 'assigned_fit')['points'])->toBe(5)
        ->and(p2aFactor(p2aPair($candidates, $otherVehicle, $otherDriver), 'assigned_fit')['points'])->toBe(0);
});

it('orders equal scores deterministically by vehicle then driver', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $second = p2aVehicle();
    $third = p2aVehicle();
    $secondDriver = p2aDriver($second);
    $thirdDriver = p2aDriver($third);
    $reservation = p2aReservation($vehicle, $driver);
    $dispatcher = p2aUser();

    $first = p2aRecommend($reservation, $dispatcher)['candidates'];
    $repeat = p2aRecommend($reservation, $dispatcher)['candidates'];
    $tied = collect($first)
        ->filter(fn (array $candidate): bool => in_array($candidate['vehicle_id'], [$second->id, $third->id], true)
            && in_array($candidate['driver_id'], [$secondDriver->id, $thirdDriver->id], true))
        ->map(fn (array $candidate): array => [$candidate['vehicle_id'], $candidate['driver_id']])
        ->values()
        ->all();

    expect($first[0])->toMatchArray(['rank' => 1, 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id])
        ->and($tied)->toBe([
            [$second->id, $secondDriver->id],
            [$second->id, $thirdDriver->id],
            [$third->id, $secondDriver->id],
            [$third->id, $thirdDriver->id],
        ])
        ->and(collect($repeat)->map(fn (array $candidate): array => [$candidate['vehicle_id'], $candidate['driver_id'], $candidate['score']])->all())
        ->toBe(collect($first)->map(fn (array $candidate): array => [$candidate['vehicle_id'], $candidate['driver_id'], $candidate['score']])->all());
});

it('returns at most ten ranked candidates', function () {
    p2aEnable();
    $vehicles = collect(range(1, 4))->map(fn (): Vehicle => p2aVehicle());
    $drivers = $vehicles->take(3)->map(fn (Vehicle $vehicle): Driver => p2aDriver($vehicle));
    $reservation = p2aReservation($vehicles->first(), $drivers->first());

    $data = p2aRecommend($reservation);

    expect($data['eligible_count'])->toBe(12)
        ->and($data['candidates'])->toHaveCount(10)
        ->and(collect($data['candidates'])->pluck('rank')->all())->toBe(range(1, 10));
});

/** @return array{status: string, points: int, detail: string} */
function p2aVehicleTypeFactor(?string $requestType, ?string $vehicleType): array
{
    $method = new ReflectionMethod(DispatchRecommendationService::class, 'vehicleTypeFactor');

    return $method->invoke(
        app(DispatchRecommendationService::class),
        new Reservation(['request_type' => $requestType]),
        ['vehicle_type' => $vehicleType],
    );
}

it('scores vehicle type against the recorded request category', function (?string $requestType, string $vehicleType, int $points) {
    $factor = p2aVehicleTypeFactor($requestType, $vehicleType);

    expect($factor['status'])->toBe('scored')
        ->and($factor['points'])->toBe($points)
        ->and($factor['points'])->toBeLessThanOrEqual(5);
})->with([
    'emergency response, ambulance' => ['emergency_response', 'Ambulance', 5],
    'emergency response, SUV' => ['emergency_response', 'SUV', 2],
    'legacy emergency transfer, ambulance' => ['Emergency Transfer', 'Ambulance', 5],
    'emergency, lower-case ambulance' => ['emergency_response', 'ambulance', 5],
    'patient transfer, ambulance' => ['patient_transfer', 'Ambulance', 5],
    'patient transfer, service vehicle' => ['patient_transfer', 'Service Vehicle', 3],
    'legacy patient transport, SUV' => ['Patient Transport', 'SUV', 3],
    'legacy medical appointment, ambulance' => ['Medical Appointment', 'Ambulance', 5],
    'medical supply delivery, ambulance' => ['medical_supply_delivery', 'Ambulance', 3],
    'medical supply delivery, service vehicle' => ['medical_supply_delivery', 'Service Vehicle', 5],
    'legacy supply delivery, motorcycle' => ['Supply Delivery', 'Motorcycle', 5],
    'supplier pickup, service vehicle' => [Reservation::SUPPLIER_PICKUP, 'Service Vehicle', 5],
    'laboratory specimen, ambulance' => ['laboratory_specimen_transport', 'Ambulance', 3],
    'laboratory specimen, motorcycle' => ['laboratory_specimen_transport', 'Motorcycle', 5],
    'legacy laboratory transport, service vehicle' => ['Laboratory Transport', 'Service Vehicle', 5],
    'equipment transfer, SUV' => ['equipment_transfer', 'SUV', 5],
    'staff transport, SUV' => ['staff_transport', 'SUV', 5],
    'administrative trip, ambulance' => ['administrative_trip', 'Ambulance', 3],
    'legacy administrative trip, service vehicle' => ['Administrative Trip', 'Service Vehicle', 5],
    'no request type, service vehicle' => [null, 'Service Vehicle', 5],
]);

it('never classifies medical supply delivery as patient transport', function (string $requestType) {
    foreach (Vehicle::TYPE_OPTIONS as $vehicleType) {
        $factor = p2aVehicleTypeFactor($requestType, $vehicleType);

        expect($factor['detail'])->not->toContain('patient transport')
            ->and($factor['detail'])->not->toContain('emergency')
            ->and($factor['points'])->toBe($vehicleType === 'Ambulance' ? 3 : 5);
    }
})->with(['medical_supply_delivery', 'Supply Delivery']);

it('reports an unrecorded vehicle type as unavailable instead of guessing', function (?string $vehicleType) {
    $factor = p2aVehicleTypeFactor('patient_transfer', $vehicleType);

    expect($factor)->toBe([
        'status' => 'unavailable',
        'points' => 0,
        'detail' => 'Vehicle type is not one of the recorded fleet vehicle types.',
    ]);
})->with(['Van', 'Truck', '', null]);

it('applies the vehicle type mapping through the recommendation endpoint', function (string $requestType, int $points) {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver, ['request_type' => $requestType]);

    $factor = p2aFactor(p2aPair(p2aRecommend($reservation)['candidates'], $vehicle, $driver), 'vehicle_type');

    expect($factor['status'])->toBe('scored')
        ->and($factor['points'])->toBe($points);
})->with([
    'medical supply delivery' => ['medical_supply_delivery', 5],
    'patient transfer' => ['patient_transfer', 3],
]);

it('does not reject or penalize drivers without recorded history', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver);

    $data = p2aRecommend($reservation);

    expect($driver->fresh()->experience)->toBeNull()
        ->and($data['recommended']['driver_id'])->toBe($driver->id)
        ->and(collect($data['algorithm']['factors'])->pluck('key')->all())
        ->toBe(['proximity', 'assigned_fit', 'traffic', 'energy', 'vehicle_type', 'maintenance']);
});

/* -------------------------------------------------------------------------
 | Operational safety, providers and revalidation
 * ---------------------------------------------------------------------- */

it('changes no operational record and sends no external request when generating', function () {
    p2aEnable();
    Http::fake();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $otherVehicle = p2aVehicle();
    p2aDriver($otherVehicle);
    $reservation = p2aReservation($vehicle, $driver);
    $before = [
        'reservation' => $reservation->fresh()->only(['status', 'vehicle_id', 'driver_id', 'updated_at']),
        'vehicles' => Vehicle::query()->orderBy('id')->get(['id', 'status', 'updated_at'])->toArray(),
        'drivers' => Driver::query()->orderBy('id')->get(['id', 'status', 'assigned_vehicle_id', 'updated_at'])->toArray(),
        'route' => $reservation->routePlan->fresh()->only(['status', 'updated_at']),
        'dispatches' => Dispatch::query()->count(),
        'audits' => AuditLog::query()->count(),
    ];

    p2aRecommend($reservation);

    expect($reservation->fresh()->only(['status', 'vehicle_id', 'driver_id', 'updated_at']))->toEqual($before['reservation'])
        ->and(Vehicle::query()->orderBy('id')->get(['id', 'status', 'updated_at'])->toArray())->toBe($before['vehicles'])
        ->and(Driver::query()->orderBy('id')->get(['id', 'status', 'assigned_vehicle_id', 'updated_at'])->toArray())->toBe($before['drivers'])
        ->and($reservation->routePlan->fresh()->only(['status', 'updated_at']))->toEqual($before['route'])
        ->and(Dispatch::query()->count())->toBe($before['dispatches'])
        ->and(AuditLog::query()->count())->toBe($before['audits'] + 1);
    Http::assertNothingSent();
});

it('records an audit entry without patient, contact or location data', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $location = p2aLocation($vehicle, 10);
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver);
    $dispatcher = p2aUser();

    p2aRecommend($reservation, $dispatcher);
    $audit = AuditLog::query()->where('action', 'Recommendation Generated')->sole();
    $encoded = json_encode($audit->toArray());

    expect($audit->user_id)->toBe($dispatcher->id)
        ->and($audit->module)->toBe('Dispatch Management')
        ->and($audit->new_values)->toMatchArray([
            'algorithm_version' => DispatchRecommendationService::ALGORITHM_VERSION,
            'eligible_count' => 1,
            'top_vehicle_id' => $vehicle->id,
            'top_driver_id' => $driver->id,
            'traffic_requests' => 0,
        ])
        ->and($encoded)->not->toContain('Synthetic Patient Alpha')
        ->and($encoded)->not->toContain($driver->license_number)
        ->and($encoded)->not->toContain($driver->email)
        ->and($encoded)->not->toContain((string) $location->latitude);
});

it('returns only operational fields', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $location = p2aLocation($vehicle, 10);
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver);

    $data = p2aRecommend($reservation);
    $encoded = json_encode($data);

    expect(array_keys($data['recommended']))->toBe([
        'rank', 'vehicle_id', 'vehicle_label', 'plate_number', 'vehicle_type', 'powertrain_label', 'driver_id', 'driver_name',
        'is_current_assignment', 'score', 'max_score', 'factors', 'data_gaps', 'advisories',
    ])
        ->and(array_keys($data['reservation']))->toBe(['id', 'reservation_number', 'priority'])
        ->and($encoded)->not->toContain('Synthetic Patient Alpha')
        ->and($encoded)->not->toContain($driver->license_number)
        ->and($encoded)->not->toContain($driver->email)
        ->and($encoded)->not->toContain('09170000000')
        ->and($encoded)->not->toContain((string) $location->latitude);
});

it('never calls Gemini', function () {
    p2aEnable();
    $this->mock(GeminiDispatchExplanationService::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('explain');
    });
    $vehicle = p2aVehicle();
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    expect(strtolower(json_encode(p2aRecommend($reservation))))->not->toContain('gemini');
});

it('keeps traffic ETA disabled by default and never calls TomTom', function () {
    p2aEnable();
    config(['services.tomtom.key' => 'synthetic-test-key']);
    $this->mock(TomTomRoutingService::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('calculateRoute');
    });
    $vehicle = p2aVehicle();
    p2aLocation($vehicle, 10);
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $data = p2aRecommend($reservation);

    expect($data['traffic'])->toMatchArray(['state' => 'disabled', 'requests' => 0])
        ->and(p2aFactor($data['recommended'], 'traffic'))->toMatchArray(['status' => 'disabled', 'points' => 0]);
});

it('bounds TomTom requests per recommendation and evaluates nearer vehicles first', function () {
    p2aEnable(traffic: true);
    config(['services.tomtom.key' => 'synthetic-test-key']);
    $vehicles = collect([5.0, 1.0, 4.0, 2.0, 3.0])->map(function (float $km): Vehicle {
        $vehicle = p2aVehicle();
        p2aLocation($vehicle, 10, $km);

        return $vehicle;
    });
    $driver = p2aDriver($vehicles->first());
    $reservation = p2aReservation($vehicles->first(), $driver);
    $requestedOrigins = [];
    $this->mock(TomTomRoutingService::class, function (MockInterface $mock) use (&$requestedOrigins): void {
        $mock->shouldReceive('calculateRoute')
            ->times(3)
            ->withArgs(function (array $coordinates, ?string $departAt, bool $optimize, float $timeout) use (&$requestedOrigins): bool {
                $requestedOrigins[] = round(($coordinates[0]['latitude'] - P2A_PICKUP[0]) * 111.2, 1);

                return $optimize === false && $timeout === DispatchRecommendationService::TRAFFIC_TIMEOUT_SECONDS;
            })
            ->andReturn(['travel_time_seconds' => 240, 'traffic_delay_seconds' => 0, 'no_traffic_travel_time_seconds' => 240]);
    });

    $data = p2aRecommend($reservation);
    $limited = collect($data['candidates'])->filter(
        fn (array $candidate): bool => in_array($candidate['vehicle_id'], [$vehicles[0]->id, $vehicles[2]->id], true)
    );

    expect($data['traffic'])->toMatchArray(['state' => 'enabled', 'requests' => 3, 'request_limit' => 3])
        ->and($requestedOrigins)->toBe([1.0, 2.0, 3.0])
        ->and($limited)->not->toBeEmpty();
    foreach ($limited as $candidate) {
        expect(p2aFactor($candidate, 'traffic')['status'])->toBe('unavailable')
            ->and(p2aFactor($candidate, 'traffic')['detail'])->toContain('limit of 3 TomTom requests');
    }
});

it('awards no traffic delay points when the delay is unknown', function () {
    p2aEnable(traffic: true);
    config(['services.tomtom.key' => 'synthetic-test-key']);
    $this->mock(TomTomRoutingService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('calculateRoute')->once()->andReturn(['travel_time_seconds' => 240]);
    });
    $vehicle = p2aVehicle();
    p2aLocation($vehicle, 10);
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $traffic = p2aFactor(p2aRecommend($reservation)['recommended'], 'traffic');

    expect($traffic)->toMatchArray(['status' => 'scored', 'points' => 10])
        ->and($traffic['detail'])->toContain('no delay points were awarded');
});

it('falls back transparently when TomTom fails, is unconfigured or GPS is stale: :dataset', function (string $case) {
    p2aEnable(traffic: true);
    config(['services.tomtom.key' => $case === 'not configured' ? '' : 'synthetic-test-key']);
    $this->mock(TomTomRoutingService::class, function (MockInterface $mock) use ($case): void {
        if ($case === 'provider failure') {
            $mock->shouldReceive('calculateRoute')->once()->andThrow(new RuntimeException('Synthetic timeout'));
        } else {
            $mock->shouldNotReceive('calculateRoute');
        }
    });
    $vehicle = p2aVehicle();
    p2aLocation($vehicle, $case === 'stale GPS' ? 900 : 10);
    $reservation = p2aReservation($vehicle, p2aDriver($vehicle));

    $data = p2aRecommend($reservation);
    $traffic = p2aFactor($data['recommended'], 'traffic');

    expect($traffic['points'])->toBe(0)
        ->and($traffic['status'])->toBe($case === 'not configured' ? 'disabled' : 'unavailable')
        ->and($traffic['detail'])->not->toContain('Synthetic timeout')
        ->and($data['recommended']['vehicle_id'])->toBe($vehicle->id);
})->with(['provider failure', 'not configured', 'stale GPS']);

it('revalidates a recommended pair on submission without choosing another pair', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $recommendedVehicle = p2aVehicle(['current_fuel' => 50]);
    $recommendedDriver = p2aDriver($recommendedVehicle);
    $reservation = p2aReservation($vehicle, $driver);
    $dispatcher = p2aUser();

    $recommended = p2aPair(p2aRecommend($reservation, $dispatcher)['candidates'], $recommendedVehicle, $recommendedDriver);
    expect($recommended)->not->toBeNull();

    $recommendedDriver->update(['license_expiry' => '2026-09-30']);

    $this->actingAs($dispatcher)->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $recommended['vehicle_id'],
        'driver_id' => $recommended['driver_id'],
        'score' => 60,
        'recommended' => true,
    ])->assertUnprocessable();

    expect(Dispatch::query()->where('reservation_id', $reservation->id)->exists())->toBeFalse()
        ->and($reservation->fresh())
        ->vehicle_id->toBe($vehicle->id)
        ->driver_id->toBe($driver->id);
});

it('dispatches a still-eligible recommended pair only through the normal dispatch store', function () {
    p2aEnable();
    $vehicle = p2aVehicle();
    $driver = p2aDriver($vehicle);
    $reservation = p2aReservation($vehicle, $driver);
    $dispatcher = p2aUser();

    $recommended = p2aRecommend($reservation, $dispatcher)['recommended'];
    expect(Dispatch::query()->count())->toBe(0);

    $this->actingAs($dispatcher)->postJson(route('dispatch.store'), [
        'reservation_id' => $reservation->id,
        'vehicle_id' => $recommended['vehicle_id'],
        'driver_id' => $recommended['driver_id'],
    ])->assertCreated();

    expect($reservation->fresh())
        ->vehicle_id->toBe($recommended['vehicle_id'])
        ->driver_id->toBe($recommended['driver_id']);
});
