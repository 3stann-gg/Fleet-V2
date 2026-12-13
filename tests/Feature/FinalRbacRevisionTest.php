<?php

use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\DispatchReassignment;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\RouteEstimateProvenance;
use App\Models\RoutePlan;
use App\Models\SanitationLog;
use App\Models\TrafficViolation;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\ReservationPolicy;
use App\Services\RouteEstimateProvenanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

function finalRbacReservation(User $user): Reservation
{
    $vehicle = Vehicle::query()->create([
        'plate_number' => fake()->unique()->bothify('FR-####'), 'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1', 'brand' => 'Synthetic', 'model' => 'Security Fixture',
        'capacity' => 4, 'fuel_type' => 'Gasoline', 'powertrain_type' => 'gasoline',
        'tank_capacity' => 50, 'current_fuel' => 35, 'current_odometer' => 100,
        'transmission_type' => 'automatic', 'insurance_expiry' => now()->addYear()->toDateString(),
        'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $driver = Driver::query()->create([
        'first_name' => 'Synthetic', 'last_name' => 'Driver',
        'license_number' => fake()->unique()->bothify('FR-LIC-####'), 'license_class' => 'Professional',
        'license_expiry' => now()->addYear()->toDateString(), 'clutch_authorization' => 'AT',
        'contact_number' => '09000000000', 'status' => 'Available', 'assigned_vehicle_id' => $vehicle->id,
    ]);
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::query()->create(['driver_id' => $driver->id, 'vehicle_type' => $vehicle->vehicle_type]);

    return Reservation::query()->create([
        'reservation_number' => fake()->unique()->bothify('FR-RSV-####'), 'requested_by' => $user->id,
        'request_type' => 'Administrative Trip', 'department' => 'Synthetic Operations',
        'pickup_location' => 'Synthetic Origin', 'destination' => 'Synthetic Destination',
        'schedule_date' => now()->addDay()->toDateString(), 'schedule_time' => '09:00:00',
        'priority' => 'Normal', 'status' => 'Pending', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);
}

/** @return array<string, int> */
function finalRbacProtectedFixtures(User $user): array
{
    $reservation = finalRbacReservation($user);
    $route = RoutePlan::query()->create([
        'route_number' => 'FR-ROUTE-001', 'reservation_id' => $reservation->id,
        'origin' => 'Synthetic Origin', 'destination' => 'Synthetic Destination', 'department' => 'Synthetic Operations',
        'departure_date' => $reservation->schedule_date, 'departure_time' => '09:00:00',
        'estimated_distance' => '12.00', 'estimated_time' => 15, 'status' => 'Draft',
    ]);
    $route->stops()->create(['stop_order' => 1, 'location' => 'Synthetic Stop', 'latitude' => '14.6100000', 'longitude' => '121.0100000']);
    $route->forceFill(['estimate_revision' => 1])->save();
    $route->refresh()->load(['stops', 'reservation']);
    $provenance = new RouteEstimateProvenanceService;
    (new RouteEstimateProvenance)->forceFill([
        'route_plan_id' => $route->id, 'reservation_id' => $reservation->id, 'calculation_mode' => 'manual',
        'snapshot_version' => 1, 'route_snapshot' => $provenance->snapshot($route),
        'route_snapshot_hash' => $provenance->fingerprint($route),
        'estimated_distance_km' => '12.00', 'estimated_duration_minutes' => 15,
        'source_route_revision' => 0, 'saved_route_revision' => 1,
        'verification_status' => 'current', 'current_marker' => 1, 'accepted_at_utc' => now(),
    ])->save();
    $dispatch = Dispatch::query()->create([
        'dispatch_number' => 'FR-DSP-001', 'reservation_id' => $reservation->id,
        'dispatch_date' => $reservation->schedule_date, 'departure_time' => '09:00:00', 'trip_status' => 'Pending',
    ]);
    $reassignment = DispatchReassignment::query()->create([
        'dispatch_id' => $dispatch->id, 'requested_by' => $user->id, 'reason' => 'Synthetic review', 'status' => 'Requested',
        'original_vehicle_id' => $reservation->vehicle_id, 'original_driver_id' => $reservation->driver_id,
    ]);
    $maintenance = Maintenance::query()->create([
        'maintenance_number' => 'FR-MNT-001', 'vehicle_id' => $reservation->vehicle_id, 'request_type' => 'Normal',
        'maintenance_type' => 'Preventive Maintenance', 'description' => 'Synthetic inspection',
        'maintenance_date' => today(), 'priority' => 'Normal', 'status' => 'Scheduled', 'cost' => 0,
    ]);
    $fuel = FuelLog::query()->create([
        'fuel_number' => 'FR-FUEL-001', 'vehicle_id' => $reservation->vehicle_id, 'driver_id' => $reservation->driver_id,
        'fuel_amount' => 10, 'cost_per_liter' => 50, 'cost' => 500, 'odometer' => 100, 'date' => today(), 'fuel_type' => 'Gasoline',
    ]);
    $sanitation = SanitationLog::query()->create([
        'vehicle_id' => $reservation->vehicle_id, 'reason' => 'routine_end_of_trip',
        'cleaning_type' => 'routine_cleaning', 'status' => 'pending',
    ]);
    $violation = TrafficViolation::factory()->create(['vehicle_id' => $reservation->vehicle_id, 'driver_id' => $reservation->driver_id, 'reported_by' => $user->id]);
    AuditLog::query()->create(['user_id' => $user->id, 'module' => 'Synthetic security fixture', 'action' => 'Created', 'description' => 'Synthetic baseline']);

    return ['vehicle' => $reservation->vehicle_id, 'driver' => $reservation->driver_id, 'reservation' => $reservation->id,
        'routePlan' => $route->id, 'dispatch' => $dispatch->id, 'reassignment' => $reassignment->id,
        'maintenance' => $maintenance->id, 'fuelLog' => $fuel->id, 'sanitationLog' => $sanitation->id, 'trafficViolation' => $violation->id];
}

/** @return array<string, array<string>> */
function finalRbacDatabaseState(): array
{
    $state = [];
    foreach (DB::connection()->getSchemaBuilder()->getTables() as $table) {
        $state[$table['name']] = DB::table($table['name'])->get()->map(fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR))->sort()->values()->all();
    }
    ksort($state);

    return $state;
}

it('permits only the final approved non-view permissions for privileged roles', function (string $role, array $writes) {
    $user = User::factory()->make(['role' => $role]);
    $actual = array_values(array_filter(config('fleet_rbac.permissions.'.$role), fn (string $permission): bool => ! str_ends_with($permission, '.view')));
    expect($actual)->toEqualCanonicalizing($writes);
    foreach (array_unique(array_merge(...array_values(config('fleet_rbac.permissions')))) as $permission) {
        expect(Gate::forUser($user)->allows($permission))->toBe($user->hasPermission($permission));
    }
    expect(Gate::forUser($user)->allows('unknown.permission'))->toBeFalse();
})->with([
    ['it_admin', ['users.create', 'users.update', 'users.activate', 'users.deactivate', 'users.assign_role', 'settings.general.update']],
    ['fleet_manager', ['vehicles.create', 'vehicles.update', 'vehicles.archive', 'vehicles.odometer_correction.approve', 'battery_health.update',
        'drivers.create', 'drivers.update', 'drivers.archive', 'driver_qualifications.update', 'reservations.approve', 'reservations.reject',
        'traffic_violations.review', 'traffic_violations.archive', 'traffic_violations.settlement', 'settings.fuel_stations.update',
        'settings.maintenance_catalog.update']],
]);

dataset('final rbac operational writes', [
    ['POST', '/dispatch'], ['PUT', '/dispatch/{dispatch}'], ['POST', '/dispatch/bulk-archive'],
    ['POST', '/dispatch/{dispatch}/accept'], ['POST', '/dispatch/{dispatch}/transition'],
    ['POST', '/dispatch/{dispatch}/archive'], ['POST', '/dispatch/{dispatch}/restore'],
    ['POST', '/dispatch/{dispatch}/request-reassignment'],
    ['POST', '/dispatch/reassignments/{reassignment}/approve'], ['POST', '/dispatch/reassignments/{reassignment}/reject'],
    ['POST', '/dispatch/pre-trip-checklists'], ['POST', '/dispatch/post-trip-checklists'],
    ['POST', '/trip-logs/{dispatch}'], ['POST', '/tracking/location'],
    ['POST', '/route-planning'], ['PUT', '/route-planning/{routePlan}'],
    ['POST', '/route-planning/{routePlan}/transition'], ['POST', '/route-planning/{routePlan}/archive'],
    ['POST', '/route-planning/{routePlan}/restore'], ['POST', '/route-planning/{routePlan}/duplicate'],
    ['POST', '/maintenance'], ['PUT', '/maintenance/{maintenance}'], ['POST', '/maintenance/bulk-archive'],
    ['POST', '/maintenance/{maintenance}/transition'], ['POST', '/maintenance/{maintenance}/archive'], ['POST', '/maintenance/{maintenance}/restore'],
    ['POST', '/fuel-records'], ['PUT', '/fuel-records/{fuelLog}'], ['DELETE', '/fuel-records/{fuelLog}'], ['DELETE', '/fuel-records/bulk-delete'],
    ['POST', '/charging-records'], ['POST', '/sanitation'], ['PUT', '/sanitation/{sanitationLog}'], ['POST', '/sanitation/{sanitationLog}/transition'],
    ['POST', '/traffic-violations'], ['PUT', '/traffic-violations/{trafficViolation}'],
    ['PUT', '/cost-analysis/budget'], ['DELETE', '/cost-analysis/budget'], ['DELETE', '/cost-analysis/budget/history'],
    ['PUT', '/settings'], ['POST', '/settings/reset'], ['POST', '/drivers/{driver}/create-account'],
    ['POST', '/reports/secure-export/authorize'], ['POST', '/reports/secure-export/csv'], ['POST', '/reports/audit-export'],
    ['POST', '/reservation'], ['PUT', '/reservation/{reservation}'], ['POST', '/reservation/bulk-archive'],
    ['POST', '/reservation/{reservation}/archive'], ['POST', '/reservation/{reservation}/restore'],
]);

it('rejects direct operational writes before validation or side effects', function (string $method, string $uri, string $role) {
    Http::preventStrayRequests();
    Notification::fake();
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);
    $this->actingAs($user);
    $fixtures = finalRbacProtectedFixtures($user);
    foreach ($fixtures as $parameter => $id) {
        $uri = str_replace('{'.$parameter.'}', (string) $id, $uri);
    }
    $before = finalRbacDatabaseState();
    $this->json($method, $uri, ['ids' => [$fixtures['reservation']], 'status' => 'Cancelled', 'role' => 'it_admin'])->assertForbidden();
    expect(finalRbacDatabaseState())->toBe($before);
    Notification::assertNothingSent();
    Http::assertNothingSent();
})->with('final rbac operational writes')->with(['it_admin', 'fleet_manager']);

it('separates settlement authorization from missing payment evidence without side effects', function (string $role) {
    Http::preventStrayRequests();
    Notification::fake();
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);
    $violation = TrafficViolation::factory()->create(['status' => 'for_settlement', 'payment_status' => 'unpaid']);
    $this->actingAs($user);
    $before = finalRbacDatabaseState();
    $response = $this->putJson(route('traffic-violations.settlement', $violation), ['payment_status' => 'paid']);
    if ($role === 'fleet_manager') {
        $response->assertUnprocessable()->assertJsonValidationErrors(['payment_date', 'payment_reference']);
    } else {
        $response->assertForbidden();
    }
    expect(finalRbacDatabaseState())->toBe($before);
    Notification::assertNothingSent();
    Http::assertNothingSent();
})->with(['it_admin', 'dispatcher', 'driver', 'maintenance', 'department_head', 'fleet_manager']);

it('denies IT Admin vehicle driver and reservation decision mutations', function (string $method, string $uri) {
    Http::preventStrayRequests();
    $user = User::factory()->create(['role' => 'it_admin', 'status' => 'active']);
    $this->actingAs($user);
    $fixtures = finalRbacProtectedFixtures($user);
    foreach ($fixtures as $parameter => $id) {
        $uri = str_replace('{'.$parameter.'}', (string) $id, $uri);
    }
    $before = finalRbacDatabaseState();
    $this->json($method, $uri)->assertForbidden();
    expect(finalRbacDatabaseState())->toBe($before);
    Http::assertNothingSent();
})->with([
    ['POST', '/fleet'], ['PUT', '/fleet/{vehicle}'], ['POST', '/fleet/bulk-archive'],
    ['POST', '/fleet/{vehicle}/archive'], ['POST', '/fleet/{vehicle}/restore'],
    ['POST', '/drivers'], ['PUT', '/drivers/{driver}'], ['POST', '/drivers/bulk-archive'],
    ['POST', '/drivers/{driver}/archive'], ['POST', '/drivers/{driver}/restore'],
    ['POST', '/reservation/{reservation}/approve'], ['POST', '/reservation/{reservation}/reject'],
    ['PUT', '/traffic-violations/{trafficViolation}/review'],
    ['POST', '/traffic-violations/{trafficViolation}/archive'], ['POST', '/traffic-violations/{trafficViolation}/restore'],
]);

it('keeps decision permissions independent of generic reservation editing', function (string $role) {
    $user = User::factory()->make(['role' => $role]);
    $reservation = new Reservation(['status' => 'Pending']);
    $policy = new ReservationPolicy;
    expect($policy->approve($user, $reservation))->toBeTrue()
        ->and($policy->reject($user, $reservation))->toBeTrue()
        ->and($policy->update($user, $reservation))->toBe($role === 'dispatcher');
})->with(['fleet_manager', 'dispatcher']);

it('rejects planned saves even with test-only capabilities enabled', function (string $role, bool $enabled, string $action) {
    Http::preventStrayRequests();
    foreach (['planned_departure_enabled', 'planned_proof_issuance_enabled', 'planned_apply_enabled', 'planned_save_enabled'] as $flag) {
        config(['services.tomtom.'.$flag => $enabled]);
    }
    config(['services.route_estimates.provenance_recording_enabled' => $enabled]);
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);
    $this->actingAs($user);
    $fixtures = finalRbacProtectedFixtures($user);
    $before = finalRbacDatabaseState();
    $payload = ['departure_mode' => 'planned', 'expected_estimate_revision' => 1, 'optimization_proof' => 'untrusted-test-input'];
    $response = $action === 'update'
        ? $this->putJson(route('route-planning.update', $fixtures['routePlan']), $payload)
        : $this->postJson(route('route-planning.transition', $fixtures['routePlan']), [...$payload, 'status' => 'Ready For Dispatch']);
    $response->assertForbidden();
    expect(finalRbacDatabaseState())->toBe($before);
    Http::assertNothingSent();
})->with(['it_admin', 'fleet_manager'])->with([false, true])->with(['update', 'transition']);

it('renders the final role actions without changing module visibility or design', function (string $role) {
    Http::preventStrayRequests();
    $user = User::factory()->create(['role' => $role, 'status' => 'active', 'department' => 'Synthetic Operations']);
    $this->actingAs($user);
    $fixtures = finalRbacProtectedFixtures($user);
    $manager = $role === 'fleet_manager';
    foreach (['fleet' => ['vehiclePermissions', $manager], 'driver' => ['driverPermissions', $manager],
        'dispatch' => ['dispatchPermissions', false], 'route-planning' => ['routePermissions', false],
        'maintenance' => ['maintenancePermissions', false]] as $page => [$variable, $canCreate]) {
        $this->get('/'.$page)->assertSuccessful()->assertViewHas($variable, fn (array $permissions): bool => $permissions['canCreate'] === $canCreate && $permissions['canUpdate'] === $canCreate);
    }
    $this->get(route('reservation.index'))->assertSuccessful()
        ->assertViewHas('reservationPermissions', fn (array $permissions): bool => ! $permissions['canCreate'] && ! $permissions['canUpdate'] && ! $permissions['canArchive'] && $permissions['canApprove'] === $manager && $permissions['canReject'] === $manager)
        ->assertDontSee('id="addReservationBtn"', false)->assertDontSee('id="editReservationFromViewBtn"', false);
    $settings = $this->get(route('settings'))->assertSuccessful()
        ->assertDontSee('id="resetFleetSettings"', false)->assertDontSee('id="exportFleetSettings"', false);
    if ($manager) {
        $settings->assertSee('You can manage contractual fuel stations')
            ->assertSee('id="addFuelStation"', false)->assertDontSee('id="saveFleetSettings"', false);
    } else {
        $settings->assertSee('You can edit General Fleet settings.')
            ->assertSee('id="saveFleetSettings"', false)->assertDontSee('id="addFuelStation"', false);
    }
    $document = new DOMDocument;
    @$document->loadHTML($settings->getContent());
    $xpath = new DOMXPath($document);
    $fields = $xpath->query('//fieldset[contains(@class,"settings-permission-fields")]');
    expect($fields->item(0)?->hasAttribute('disabled'))->toBe($manager)
        ->and($fields->item(1)?->hasAttribute('disabled'))->toBeTrue()
        ->and($xpath->query('//*[@id="settingsFuelRequireStation"]/ancestor::fieldset')->item(0)?->hasAttribute('disabled'))->toBeTrue()
        ->and($xpath->query('//*[@id="fuelStationsTableBody"]/ancestor::fieldset')->item(0)?->hasAttribute('disabled'))->toBe(! $manager);
    if ($manager) {
        $this->get(route('user-management.index'))->assertForbidden();
    } else {
        $this->get(route('user-management.index'))->assertSuccessful();
    }
    foreach (['dashboard', 'driver-performance', 'traffic-violations', 'fuel', 'cost-analysis', 'reports', 'audit-logs', 'sanitation', 'profile'] as $page) {
        $this->get('/'.$page)->assertSuccessful();
    }
    Http::assertNothingSent();
})->with(['it_admin', 'fleet_manager']);

it('preserves eligible decisions and rejects ineligible decisions without writes', function (string $role, string $action, string $state) {
    Http::preventStrayRequests();
    Notification::fake();
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);
    $reservation = finalRbacReservation($user);
    match ($state) {
        'approved' => $reservation->update(['status' => 'Approved']),
        'archived' => $reservation->update(['archived_at' => now()]),
        'unassigned' => $reservation->update(['driver_id' => null]),
        'expired_license' => $reservation->driver->update(['license_expiry' => today()->subDay()]),
        'unavailable_vehicle' => $reservation->vehicle->update(['status' => 'Under Maintenance']),
        default => null,
    };
    $this->actingAs($user);
    $before = finalRbacDatabaseState();
    $response = $this->postJson(route('reservation.'.$action, $reservation));
    if ($state === 'valid') {
        $response->assertSuccessful();
        expect($reservation->refresh()->status)->toBe($action === 'approve' ? 'Approved' : 'Rejected');
        expect(AuditLog::query()->where('action', $action === 'approve' ? 'Approved' : 'Rejected')->exists())->toBeTrue();
    } else {
        $response->assertUnprocessable();
        expect(finalRbacDatabaseState())->toBe($before);
        Notification::assertNothingSent();
    }
    Http::assertNothingSent();
})->with(['fleet_manager', 'dispatcher'])->with(['approve', 'reject'])
    ->with(['valid', 'approved', 'archived', 'unassigned', 'expired_license', 'unavailable_vehicle']);

it('prepares synthetic authorized page and API evidence for the final role browser review', function (string $role) {
    Http::preventStrayRequests();
    $user = User::factory()->create(['role' => $role, 'status' => 'active', 'department' => 'Synthetic Operations']);
    $this->actingAs($user);
    $fixtures = finalRbacProtectedFixtures($user);
    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    foreach (['dashboard', 'fleet', 'driver', 'reservation', 'dispatch', 'route-planning', 'maintenance', 'sanitation',
        'fuel', 'cost-analysis', 'reports', 'audit-logs', 'settings', 'traffic-violations', 'driver-performance', 'profile', 'user-management'] as $page) {
        $response = $this->get('/'.$page);
        if ($role === 'fleet_manager' && $page === 'user-management') {
            $response->assertForbidden();

            continue;
        }
        $response->assertSuccessful();
        if (is_string($directory) && is_dir($directory)) {
            file_put_contents($directory.'/rbac-'.$role.'-'.$page.'.html', $response->getContent());
        }
    }
    foreach (['/dashboard/data', '/fleet', '/fleet/stats', '/fleet/available', '/fleet/capabilities', '/fleet/'.$fixtures['vehicle'],
        '/drivers', '/drivers/available', '/drivers/'.$fixtures['driver'], '/reservation', '/reservation/stats',
        '/reservation/capabilities', '/reservation/next-number', '/reservation/hospital-facilities', '/reservation/'.$fixtures['reservation'],
        '/dispatch', '/dispatch/available-reservations', '/dispatch/next-number', '/dispatch/'.$fixtures['dispatch'],
        '/route-planning', '/route-planning/stats', '/route-planning/next-number', '/route-planning/map-overview', '/route-planning/available-reservations',
        '/route-planning/'.$fixtures['routePlan'], '/maintenance', '/maintenance/available-vehicles', '/maintenance/next-number',
        '/maintenance/'.$fixtures['maintenance'], '/fuel-records', '/fuel-records/next-number', '/charging-records',
        '/cost-analysis/data', '/cost-analysis/energy-analytics', '/cost-analysis/budget', '/cost-analysis/budget/history',
        '/reports/data', '/settings/data', '/settings/accounts', '/sanitation', '/driver-performance/data', '/tracking/vehicles'] as $endpoint) {
        $response = $this->getJson($endpoint === '/cost-analysis/energy-analytics'
            ? $endpoint.'?'.http_build_query(['start_date' => today()->startOfMonth()->toDateString(), 'end_date' => today()->toDateString()])
            : $endpoint);
        $this->assertContains($response->status(), [200, 403], $endpoint);
        if (is_string($directory) && is_dir($directory)) {
            file_put_contents($directory.'/rbac-'.$role.'-api-'.str_replace('/', '_', trim($endpoint, '/')).'.json', json_encode([
                'status' => $response->status(), 'body' => $response->json(),
            ], JSON_THROW_ON_ERROR));
        }
    }
    Http::assertNothingSent();
})->with(['it_admin', 'fleet_manager']);
