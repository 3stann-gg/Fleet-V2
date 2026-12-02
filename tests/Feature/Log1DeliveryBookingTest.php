<?php

use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverLicenseCode;
use App\Models\DriverVehicleQualification;
use App\Models\FleetSetting;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\TripLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Log1DeliveryBooking;
use App\Services\Log1DeliveryClient;
use App\Support\Log1ReservationIdentity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

const LOG1_BOOKING_BASE = 'https://supply-staging-hims2.hostforgeplatforms.com/api/v1/integrations';
const LOG1_BOOKING_ID = 'MR-demo-aB-0001';

function log1BookingDelivery(array $changes = []): array
{
    return array_replace([
        'delivery_id' => LOG1_BOOKING_ID,
        'status' => 'ready_for_scheduling',
        'supply_status' => 'issued',
        'department' => 'Synthetic Receiving Department',
        'urgency' => 'urgent',
        'required_date' => '2026-12-28',
        'issued_at' => '2026-11-24T04:40:11Z',
        'acknowledged_at' => null,
        'delivery_method' => 'fleet',
        'pickup_contact' => null,
        'destination' => [
            'department' => 'Synthetic Receiving Department',
            'location' => 'Synthetic Receiving Bay',
            'address' => '1 Example Hospital Road',
            'contact' => ['name' => 'Synthetic Receiver', 'phone' => '09000000000'],
        ],
        'delivery_time_window' => ['start' => '08:00', 'end' => '10:00', 'timezone' => 'Asia/Manila'],
        'items' => [[
            'sku' => 'SUP-001', 'name' => 'Synthetic Gauze', 'quantity' => 12, 'unit' => 'piece',
            'pickup_location' => 'Synthetic Warehouse',
        ]],
    ], $changes);
}

function fakeLog1BookingLookup(array ...$responses): void
{
    $sequence = Http::sequence();
    foreach ($responses as $response) {
        $sequence->push($response);
    }
    $base = config('services.log1.outbound.base_url');
    Http::fake([$base.'/fleet/deliveries/*' => $sequence]);
}

function log1BookingUrl(string $id = LOG1_BOOKING_ID, string $action = 'book'): string
{
    return route('reservation.log1-deliveries.'.$action, ['deliveryId' => $id]);
}

function log1ReviewedBooking(TestCase $test, string $id = LOG1_BOOKING_ID): array
{
    $response = $test->get(log1BookingUrl($id, 'show'))->assertOk();
    preg_match('/name="review_token" value="([0-9a-f]{64})"/', $response->getContent(), $token);
    expect($token)->toHaveCount(2);

    return ['review_token' => $token[1], 'schedule_date' => '2026-11-30', 'schedule_time' => '13:15'];
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-29 10:00'));
    config([
        'services.log1.enabled' => true,
        'services.log1.delivery_booking_enabled' => true,
        'services.log1.outbound.base_url' => LOG1_BOOKING_BASE,
        'services.log1.outbound.key' => 'synthetic-booking-key',
    ]);
    Http::preventStrayRequests();
});

it('rejects direct booking and keeps read-only preview when either flag is disabled', function (string $flag) {
    config([$flag => false]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl(), [])->assertServiceUnavailable();
    $this->assertDatabaseCount('reservations', 0)->assertDatabaseCount('log1_delivery_reservations', 0);
    Http::assertNothingSent();

    if ($flag === 'services.log1.delivery_booking_enabled') {
        fakeLog1BookingLookup(['data' => log1BookingDelivery()]);
        $this->get(log1BookingUrl(action: 'show'))->assertOk()->assertDontSee('Create Fleet Reservation');
    }
})->with(['services.log1.enabled', 'services.log1.delivery_booking_enabled']);

it('fails closed before the migration and resumes ordinary creation after the schema is applied', function () {
    $migration = require database_path('migrations/2026_11_29_232123_create_log1_delivery_reservations_and_reservation_number_sequences.php');
    $migration->down();
    config(['services.log1.enabled' => false, 'services.log1.delivery_booking_enabled' => false]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $reservation = [
        'request_type' => 'staff_transport', 'pickup_location' => 'Fleet Garage', 'destination' => 'Hospital Annex',
        'schedule_date' => '2026-11-30', 'schedule_time' => '12:00', 'priority' => 'routine',
    ];

    $this->getJson(route('reservation.next-number'))->assertOk()->assertJsonPath('reservation_number', 'RES-2026-11001');
    $this->postJson(route('reservation.store'), $reservation)->assertServiceUnavailable()->assertExactJson([
        'success' => false,
        'message' => 'Reservation creation is temporarily unavailable. Please try again later.',
    ]);
    $this->assertDatabaseCount('reservations', 0);
    Http::assertNothingSent();

    $migration->up();
    $this->postJson(route('reservation.store'), $reservation)->assertCreated()->assertJsonPath('reservation.reservation_number', 'RES-2026-11001');
    $this->assertDatabaseCount('reservations', 1)->assertDatabaseCount('log1_delivery_reservations', 0);
});

it('keeps the preview available but rejects booking when either required table is missing', function (string $missingTable) {
    Schema::drop($missingTable);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl())->assertServiceUnavailable();
    $this->assertDatabaseCount('reservations', 0);
    Http::assertNothingSent();

    fakeLog1BookingLookup(['data' => log1BookingDelivery()]);
    $this->get(log1BookingUrl(action: 'show'))->assertOk()
        ->assertSee(LOG1_BOOKING_ID)
        ->assertDontSee('Create Fleet Reservation');
})->with(['log1_delivery_reservations', 'reservation_number_sequences']);

it('restricts booking to dispatchers with both dedicated and standard permissions', function (string $role, ?string $permission) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    if ($permission !== null) {
        config(['fleet_rbac.permissions.dispatcher' => array_diff(config('fleet_rbac.permissions.dispatcher'), [$permission])]);
    }
    $this->postJson(log1BookingUrl())->assertForbidden();
    Http::assertNothingSent();
    $this->assertDatabaseCount('reservations', 0);

    if ($role === 'fleet_manager') {
        fakeLog1BookingLookup(['data' => log1BookingDelivery()]);
        $this->get(log1BookingUrl(action: 'show'))->assertOk()->assertDontSee('Create Fleet Reservation');
    }
})->with([
    ['fleet_manager', null],
    ['department_head', null],
    ['dispatcher', 'reservations.log1_deliveries.book'],
    ['dispatcher', 'reservations.view'],
    ['dispatcher', 'reservations.create'],
    ['dispatcher', 'reservations.log1_deliveries.view'],
]);

it('requires a Fleet session and registers the booking under CSRF-protected web middleware', function () {
    $this->postJson(log1BookingUrl())->assertUnauthorized();
    $route = app('router')->getRoutes()->getByName('reservation.log1-deliveries.book');
    expect(app('router')->gatherRouteMiddleware($route))->toContain(PreventRequestForgery::class);
    Http::assertNothingSent();
});

it('denies booking when Reservations module access is removed', function () {
    config(['fleet_rbac.modules.reservations.dispatcher' => 'none']);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl())->assertForbidden();
    Http::assertNothingSent();
    $this->assertDatabaseCount('reservations', 0);
});

it('keeps the preview read-only for a provider without a registered source namespace', function () {
    config(['services.log1.outbound.base_url' => 'https://unregistered-log1.test/api/v1/integrations']);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl())->assertServiceUnavailable();
    Http::assertNothingSent();
    fakeLog1BookingLookup(['data' => log1BookingDelivery()]);
    $this->get(log1BookingUrl(action: 'show'))->assertOk()->assertDontSee('Create Fleet Reservation');
    $this->assertDatabaseCount('reservations', 0);
});

it('creates one minimal Fleet reservation on the dispatcher-selected schedule', function () {
    $delivery = ['data' => log1BookingDelivery()];
    fakeLog1BookingLookup($delivery, $delivery, $delivery);
    $dispatcher = User::factory()->create(['role' => 'dispatcher', 'department' => 'Fleet Operations']);
    $this->actingAs($dispatcher);
    $this->get(log1BookingUrl(action: 'show'))->assertOk()
        ->assertSee('Create Fleet Reservation')
        ->assertSee('08:00–10:00')
        ->assertSee('warehouse deadline')
        ->assertSee('name="_token"', escape: false)
        ->assertSee('id="log1ScheduleDate" value=""', escape: false)
        ->assertSee('id="log1ScheduleTime" value=""', escape: false)
        ->assertDontSee('synthetic-booking-key');
    $input = log1ReviewedBooking($this);
    $response = $this->postJson(log1BookingUrl(), [...$input, 'notes' => 'Ignore this value', 'shipment_id' => 999, 'vehicle_id' => 99])
        ->assertCreated()->assertJsonStructure(['reservation_number', 'reservation_url']);

    $reservation = Reservation::sole();
    $response->assertJsonPath('reservation_number', $reservation->reservation_number);
    $this->getJson(route('reservation.show', $reservation))->assertOk()
        ->assertJsonPath('reservation.status', 'Pending')
        ->assertJsonPath('reservation.request_type', 'medical_supply_delivery');
    $this->assertDatabaseHas('reservations', [
        'id' => $reservation->id, 'request_type' => 'medical_supply_delivery', 'requested_by' => $dispatcher->id,
        'department' => 'Fleet Operations', 'status' => 'Pending', 'priority' => 'urgent',
        'pickup_location' => 'Synthetic Warehouse', 'destination' => '1 Example Hospital Road',
        'schedule_date' => '2026-11-30', 'schedule_time' => '13:15',
        'shipment_id' => null, 'patient_name' => null, 'contact_number' => null, 'notes' => null,
        'vehicle_id' => null, 'driver_id' => null,
        'log1_delivery_identity' => Log1ReservationIdentity::digest('log1-staging', LOG1_BOOKING_ID),
    ])->assertDatabaseHas('log1_delivery_reservations', [
        'source' => 'log1-staging', 'delivery_id' => LOG1_BOOKING_ID, 'reservation_id' => $reservation->id,
        'receiving_department' => 'Synthetic Receiving Department', 'receiving_point' => 'Synthetic Receiving Bay',
    ]);
    expect(Dispatch::count())->toBe(0)->and(TripLog::count())->toBe(0)->and(RoutePlan::count())->toBe(0);
    $this->assertDatabaseHas('audit_logs', ['auditable_id' => $reservation->id, 'new_values' => null]);
    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === LOG1_BOOKING_BASE.'/fleet/deliveries/'.LOG1_BOOKING_ID
        && $request->hasHeader('X-API-Key', 'synthetic-booking-key'));
});

it('uses the Fleet approval setting and redirects a browser submission to the existing reservation view', function () {
    FleetSetting::query()->create(['settings' => ['reservations' => ['requireApproval' => false]]]);
    $delivery = ['data' => log1BookingDelivery()];
    fakeLog1BookingLookup($delivery, $delivery);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $response = $this->post(log1BookingUrl(), log1ReviewedBooking($this))->assertStatus(303);
    $reservation = Reservation::sole();
    expect($reservation->status)->toBe('Approved');
    $response->assertRedirect(route('reservation.index', ['view_reservation' => $reservation->id]));
    $this->get(route('reservation.show', $reservation))->assertOk()->assertJsonPath('reservation.id', $reservation->id);
    expect(Dispatch::count())->toBe(0)->and(TripLog::count())->toBe(0)->and(RoutePlan::count())->toBe(0);
});

it('uses the same assignment and approval workflow once the LOG 1 reservation is created', function () {
    $delivery = ['data' => log1BookingDelivery()];
    fakeLog1BookingLookup($delivery, $delivery);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl(), log1ReviewedBooking($this))->assertCreated();
    $reservation = Reservation::sole();
    $this->postJson(route('reservation.approve', $reservation))->assertUnprocessable();

    $vehicle = Vehicle::create([
        'plate_number' => 'SYN-1801', 'vehicle_type' => 'Service Vehicle', 'lto_vehicle_category' => 'M1',
        'department' => 'Fleet Operations', 'brand' => 'Synthetic', 'model' => 'Service',
        'capacity' => 4, 'powertrain_type' => 'gasoline', 'fuel_type' => 'Gasoline', 'tank_capacity' => 50,
        'current_fuel' => 35, 'current_odometer' => 100, 'transmission_type' => 'automatic',
        'insurance_expiry' => now()->addYear()->toDateString(), 'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $driver = Driver::create([
        'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => 'SYN-LIC-1801',
        'license_class' => 'Professional', 'clutch_authorization' => 'AT',
        'license_expiry' => now()->addYear()->toDateString(), 'contact_number' => '09000000000',
        'email' => 'synthetic-driver@example.test', 'assigned_vehicle_id' => $vehicle->id, 'status' => 'Available',
    ]);
    DriverLicenseCode::create(['driver_id' => $driver->id, 'code' => 'B']);
    DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => 'Service Vehicle']);

    $this->putJson(route('reservation.update', $reservation), [
        'reservation_number' => $reservation->reservation_number,
        'request_type' => 'medical_supply_delivery', 'priority' => 'urgent',
        'schedule_date' => '2026-11-30', 'schedule_time' => '13:15',
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ])->assertOk();
    $this->postJson(route('reservation.approve', $reservation))->assertOk();
    $this->assertDatabaseHas('reservations', [
        'id' => $reservation->id, 'status' => 'Approved', 'shipment_id' => null,
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);
    expect(Dispatch::count())->toBe(0)->and(TripLog::count())->toBe(0)->and(RoutePlan::count())->toBe(0);
    Http::assertSentCount(2);
});

it('preserves the legacy Medical Supply Delivery path for a numeric shipment', function () {
    Schema::create('shipments', function (Blueprint $table) {
        $table->id();
        $table->string('status');
        $table->string('origin_address');
        $table->string('destination_facility');
    });
    DB::table('shipments')->insert([
        'id' => 1801, 'status' => 'ready', 'origin_address' => 'Legacy Warehouse', 'destination_facility' => 'Legacy Facility',
    ]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(route('reservation.store'), [
        'request_type' => 'medical_supply_delivery', 'shipment_id' => 1801,
        'schedule_date' => '2026-11-30', 'schedule_time' => '13:15', 'priority' => 'urgent',
    ])->assertCreated();
    $this->assertDatabaseHas('reservations', ['shipment_id' => 1801, 'pickup_location' => 'Legacy Warehouse', 'destination' => 'Legacy Facility'])
        ->assertDatabaseCount('log1_delivery_reservations', 0);
    Http::assertNothingSent();
});

it('rejects delivery changes or blockers during revalidation', function (array $changes) {
    fakeLog1BookingLookup(['data' => log1BookingDelivery()], ['data' => log1BookingDelivery($changes)]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl(), log1ReviewedBooking($this))->assertConflict();
    $this->assertDatabaseCount('reservations', 0)->assertDatabaseCount('log1_delivery_reservations', 0);
    Http::assertSentCount(2);
})->with([
    'missing destination address' => [['destination' => ['location' => 'Synthetic Receiving Bay', 'address' => null]]],
    'multiple pickups' => [['items' => [
        log1BookingDelivery()['items'][0],
        [...log1BookingDelivery()['items'][0], 'pickup_location' => 'Second Warehouse'],
    ]]],
    'missing pickup' => [['items' => [[...log1BookingDelivery()['items'][0], 'pickup_location' => null]]]],
    'missing delivery method' => [['delivery_method' => null]],
    'non-Fleet delivery' => [['delivery_method' => 'self_pickup']],
    'acknowledged' => [['status' => 'department_acknowledged', 'supply_status' => 'acknowledged', 'acknowledged_at' => '2026-11-25T04:40:11Z']],
    'incomplete issuance' => [['status' => 'picking', 'supply_status' => 'partially_issued']],
    'changed deadline despite ongoing eligibility' => [['required_date' => '2026-12-05']],
]);

it('does not show a create action when items have multiple pickups', function () {
    fakeLog1BookingLookup(['data' => log1BookingDelivery(['items' => [
        log1BookingDelivery()['items'][0],
        [...log1BookingDelivery()['items'][0], 'pickup_location' => 'Another Warehouse'],
    ]])]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->get(log1BookingUrl(action: 'show'))->assertOk()
        ->assertSee('Items have multiple pickup locations.')
        ->assertDontSee('Create Fleet Reservation');
});

it('fails safely on a provider error or mismatched delivery ID during revalidation', function (int $status, array $body, int $expectedStatus) {
    Http::fake([
        LOG1_BOOKING_BASE.'/fleet/deliveries/'.LOG1_BOOKING_ID => Http::sequence()
            ->push(['data' => log1BookingDelivery()])
            ->push($body, $status),
    ]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl(), log1ReviewedBooking($this))->assertStatus($expectedStatus);
    $this->assertDatabaseCount('reservations', 0)->assertDatabaseCount('log1_delivery_reservations', 0);
})->with([
    'authentication rejected' => [401, [], 502],
    'delivery removed' => [404, [], 404],
    'different ID' => fn () => [200, ['data' => log1BookingDelivery(['delivery_id' => 'MR-demo-AB-0001'])], 502],
]);

it('rejects invalid delivery IDs without contacting LOG 1 or writing to Fleet', function () {
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl('MR!bad'))->assertNotFound();
    Http::assertNothingSent();
    $this->assertDatabaseCount('reservations', 0);
});

it('validates dispatcher scheduling with Fleet date limits before refetching the delivery', function () {
    FleetSetting::query()->create(['settings' => ['reservations' => ['allowSameDay' => false, 'maxAdvanceDays' => 2]]]);
    fakeLog1BookingLookup(['data' => log1BookingDelivery()]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $input = log1ReviewedBooking($this);
    $this->postJson(log1BookingUrl(), [...$input, 'schedule_date' => '2026-11-29'])->assertUnprocessable()->assertJsonValidationErrors('schedule_date');
    $this->postJson(log1BookingUrl(), [...$input, 'schedule_date' => '2026-12-02'])->assertUnprocessable()->assertJsonValidationErrors('schedule_date');
    $this->postJson(log1BookingUrl(), [...$input, 'schedule_time' => '25:10'])->assertUnprocessable()->assertJsonValidationErrors('schedule_time');
    Http::assertSentCount(1);
    $this->assertDatabaseCount('reservations', 0);
});

it('returns an identical replay and rejects a differing replay with the existing reservation link', function () {
    $delivery = ['data' => log1BookingDelivery()];
    fakeLog1BookingLookup($delivery, $delivery);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $input = log1ReviewedBooking($this);
    $created = $this->postJson(log1BookingUrl(), $input)->assertCreated()->json();
    $this->postJson(log1BookingUrl(), $input)->assertOk()->assertExactJson($created);
    $this->postJson(log1BookingUrl(), [...$input, 'schedule_time' => '14:00'])->assertConflict()
        ->assertJsonPath('reservation_number', $created['reservation_number'])
        ->assertJsonPath('reservation_url', $created['reservation_url']);
    $this->assertDatabaseCount('reservations', 1)->assertDatabaseCount('log1_delivery_reservations', 1);
    Http::assertSentCount(2);
});

it('retains the reservation link if the provider removes the delivery', function () {
    $delivery = ['data' => log1BookingDelivery()];
    Http::fake([LOG1_BOOKING_BASE.'/fleet/deliveries/*' => Http::sequence()->push($delivery)->push($delivery)->push([], 404)]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->postJson(log1BookingUrl(), log1ReviewedBooking($this))->assertCreated();
    $this->get(log1BookingUrl(action: 'show'))->assertNotFound()
        ->assertSee('View Fleet Reservation')->assertSee('Pending')->assertDontSee('Create Fleet Reservation');
    expect(Reservation::sole()->status)->toBe('Pending');
});

it('retains the link after a terminal status or archival', function (string $status, bool $archived) {
    $delivery = ['data' => log1BookingDelivery()];
    fakeLog1BookingLookup($delivery, $delivery, $delivery);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $input = log1ReviewedBooking($this);
    $this->postJson(log1BookingUrl(), $input)->assertCreated();
    Reservation::sole()->update(['status' => $status, 'archived_at' => $archived ? now() : null]);

    $this->get(log1BookingUrl(action: 'show'))->assertOk()->assertSee('View Fleet Reservation')
        ->assertSee($status)->assertDontSee('Create Fleet Reservation');
    $this->postJson(log1BookingUrl(), [...$input, 'schedule_time' => '14:00'])->assertConflict();
    $this->assertDatabaseCount('reservations', 1)->assertDatabaseCount('log1_delivery_reservations', 1);
})->with([['Cancelled', false], ['Rejected', false], ['Completed', true]]);

it('rolls back the reservation and link after a failure and allows a later retry', function () {
    $delivery = ['data' => log1BookingDelivery()];
    fakeLog1BookingLookup($delivery, $delivery, $delivery);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $input = log1ReviewedBooking($this);
    $shouldFail = true;
    AuditLog::creating(function () use (&$shouldFail): void {
        if ($shouldFail) {
            throw new RuntimeException('Synthetic save failure');
        }
    });
    $this->postJson(log1BookingUrl(), $input)->assertInternalServerError()->assertDontSee('Synthetic save failure');
    $this->assertDatabaseCount('reservations', 0)->assertDatabaseCount('log1_delivery_reservations', 0)
        ->assertDatabaseCount('reservation_number_sequences', 0);
    $shouldFail = false;
    $this->postJson(log1BookingUrl(), $input)->assertCreated();
    $this->assertDatabaseCount('reservations', 1)->assertDatabaseCount('log1_delivery_reservations', 1);
});

it('deduplicates inside the transaction when another submitter already passed preflight', function () {
    fakeLog1BookingLookup(['data' => log1BookingDelivery()]);
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $delivery = app(Log1DeliveryClient::class)->getDelivery(LOG1_BOOKING_ID);
    $service = app(Log1DeliveryBooking::class);
    $input = ['review_token' => $service->reviewToken('log1-staging', $delivery), 'schedule_date' => '2026-11-30', 'schedule_time' => '13:15'];
    $digest = $service->intentDigest($input);
    expect($service->replay('log1-staging', LOG1_BOOKING_ID, $digest))->toBeNull();
    $first = $service->create('log1-staging', $delivery, $input, $digest, $dispatcher, true);
    $second = $service->create('log1-staging', $delivery, $input, $digest, $dispatcher, true);
    expect($second['created'])->toBeFalse()->and($second['conflict'])->toBeFalse()
        ->and($second['reservation']->id)->toBe($first['reservation']->id);
    $this->assertDatabaseCount('reservations', 1)->assertDatabaseCount('log1_delivery_reservations', 1);
});

it('enforces byte-exact source identity with a database uniqueness constraint', function () {
    $link = ['source' => 'log1-staging', 'delivery_id' => LOG1_BOOKING_ID, 'intent_digest' => str_repeat('a', 64)];
    DB::table('log1_delivery_reservations')->insert([
        $link,
        [...$link, 'delivery_id' => 'MR-demo-AB-0001'],
        [...$link, 'source' => 'log1-production'],
    ]);
    expect(fn () => DB::table('log1_delivery_reservations')->insert($link))->toThrow(UniqueConstraintViolationException::class);
    $this->assertDatabaseCount('log1_delivery_reservations', 3);
});

it('shares the monthly allocator with ordinary reservations and handles numbers above 999', function () {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $this->actingAs($dispatcher);
    foreach (['RES-2026-111000', 'RES-2026-11005'] as $number) {
        Reservation::create([
            'reservation_number' => $number, 'request_type' => 'staff_transport', 'requested_by' => $dispatcher->id,
            'pickup_location' => 'Fleet Garage', 'destination' => 'Hospital Annex',
            'schedule_date' => '2026-11-30', 'schedule_time' => '16:00', 'priority' => 'routine',
        ]);
    }
    $this->getJson(route('reservation.next-number'))->assertOk()->assertJsonPath('reservation_number', 'RES-2026-111001');
    $this->postJson(route('reservation.store'), [
        'request_type' => 'staff_transport',
        'pickup_location' => 'Fleet Garage',
        'destination' => 'Hospital Annex',
        'schedule_date' => '2026-11-30',
        'schedule_time' => '12:00',
        'priority' => 'routine',
    ])->assertCreated()->assertJsonPath('reservation.reservation_number', 'RES-2026-111001');
    $delivery = ['data' => log1BookingDelivery()];
    fakeLog1BookingLookup($delivery, $delivery);
    $this->postJson(log1BookingUrl(), log1ReviewedBooking($this))->assertCreated()->assertJsonPath('reservation_number', 'RES-2026-111002');
});
