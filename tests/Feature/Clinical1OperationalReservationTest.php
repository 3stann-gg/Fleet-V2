<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverLicenseCode;
use App\Models\DriverVehicleQualification;
use App\Models\HospitalFacility;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\Clinical1\VehicleRequirements;
use Database\Seeders\VehicleCapabilitySeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(VehicleCapabilitySeeder::class);
    config(['clinical1.enabled' => true, 'clinical1.preview_enabled' => true, 'clinical1.reservation_creation_enabled' => true]);
    $this->staff = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $this->receipt = DispatchReceipt::factory()->create(['priority' => 'ROUTINE', 'passenger_count' => 2,
        'destination_zone' => 'OUTSIDE', 'location_refs' => ['origin' => 'er-verified', 'destination' => 'hospital-verified'], 'needs' => [
            'stretcher_required' => true, 'oxygen_support' => true, 'wheelchair' => true,
        ]]);
    $pickup = HospitalFacility::create(['name' => 'Synthetic ER', 'address' => '1 Test Road', 'latitude' => 10.1, 'longitude' => 120.1, 'status' => true]);
    $destination = HospitalFacility::create(['name' => 'Synthetic Ward', 'address' => '2 Test Road', 'city' => 'Synthetic City', 'province' => 'Synthetic Province', 'latitude' => 10.2, 'longitude' => 120.2, 'status' => true]);
    $this->vehicle = Vehicle::create([
        'plate_number' => 'SYN-CL1-OP', 'vehicle_type' => 'Ambulance', 'brand' => 'Synthetic', 'model' => 'Test',
        'year_model' => 2020, 'fuel_type' => 'Diesel', 'capacity' => 4, 'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $slugs = VehicleRequirements::capabilities($this->receipt);
    $this->vehicle->capabilities()->sync(VehicleCapability::whereIn('slug', $slugs)->pluck('id'));
    config([
        'clinical1.verified_zones' => ['ER' => $pickup->id, 'WARD' => $destination->id],
        'clinical1.external_locations' => [
            'er-verified' => ['zone' => 'ER', 'facility_id' => $pickup->id, 'site_ref' => 'clinic-campus'],
            'hospital-verified' => ['zone' => 'OUTSIDE', 'facility_id' => $destination->id, 'site_ref' => 'external-campus'],
        ],
        'clinical1.verified_routes' => ['er-verified>hospital-verified' => true],
        'clinical1.verified_vehicles' => [$this->vehicle->id => ['passenger_seats' => 2, 'capabilities' => $slugs]],
    ]);
    $this->proposal = ['schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00', 'priority' => 'routine'];
    $this->url = route('reservation.clinical1-transport.reservation.store', $this->receipt->external_id);
});

it('hides or rejects creation without the feature flag or reservation permission', function (): void {
    $viewer = User::factory()->create(['role' => 'fleet_manager', 'status' => 'active']);
    $this->withoutVite()->actingAs($viewer)->get(route('reservation.clinical1-transport.show', $this->receipt->external_id))
        ->assertOk()->assertDontSeeText('Create Reservation');
    $this->postJson($this->url, $this->proposal)->assertForbidden();
    config(['clinical1.reservation_creation_enabled' => false]);
    $this->actingAs($this->staff)->postJson($this->url, $this->proposal)->assertNotFound();
    $this->assertDatabaseCount('reservations', 0);
});

it('creates one pending reservation from verified data and preserves the original receipt', function (): void {
    $detail = route('reservation.clinical1-transport.show', $this->receipt->external_id);
    $this->withoutVite()->actingAs($this->staff)->get($detail)->assertOk()->assertSeeText('Create Reservation');
    $this->post($this->url, $this->proposal + ['vehicle_id' => $this->vehicle->id, 'destination' => 'Injected', 'status' => 'Approved'])
        ->assertRedirect($detail);
    $reservation = Reservation::sole();
    expect($reservation->status)->toBe('Pending')
        ->and($reservation->patient_name)->toBeNull()
        ->and($reservation->vehicle_id)->toBeNull()
        ->and($reservation->driver_id)->toBeNull()
        ->and($reservation->pickup_location)->toBe('Synthetic ER')
        ->and($reservation->destination)->toBe('Synthetic Ward')
        ->and($reservation->requiredCapabilities()->count())->toBe(4)
        ->and($this->receipt->fresh()->request_ref)->toBe($this->receipt->request_ref)
        ->and($this->receipt->fresh()->status)->toBe('REQUESTED');
    $this->get($detail)->assertOk()->assertSeeText('View Linked Reservation')->assertSeeText($reservation->reservation_number)
        ->assertDontSeeText('Create Reservation');
    $this->postJson($this->url, $this->proposal)->assertConflict();
    $this->assertDatabaseCount('reservations', 1);
    $this->assertDatabaseCount('clinical1_reservation_links', 1);
    $this->assertDatabaseCount('clinical1_status_outbox', 0);
    expect(DB::table('audit_logs')->where('auditable_id', $reservation->id)->where('action', 'Created')->value('request_path'))
        ->toBe('reservation/clinical1-transport/{externalId}/reservation');
    $this->assertDatabaseCount('dispatch', 0);
    $this->assertDatabaseCount('trip_logs', 0);
});

it('blocks incomplete schedules, patient names, unapproved routes, emergency and outside requests', function (): void {
    $this->actingAs($this->staff)->postJson($this->url, [])
        ->assertUnprocessable()->assertJsonValidationErrors(['schedule_date', 'schedule_time']);
    $this->postJson($this->url, $this->proposal + ['patient_name' => 'Synthetic Name'])->assertUnprocessable()
        ->assertJsonValidationErrors('patient_name');
    $this->from(route('reservation.clinical1-transport.show', $this->receipt->external_id))
        ->post($this->url, $this->proposal + ['patient_name' => 'Synthetic Name'])
        ->assertSessionHasErrors('patient_name')
        ->assertSessionMissing('_old_input.patient_name');
    config(['clinical1.verified_routes' => []]);
    $this->postJson($this->url, $this->proposal)->assertUnprocessable()->assertJsonValidationErrors('external_route');

    $this->receipt->update(['location_refs' => null, 'priority' => 'EMERGENCY']);
    $this->postJson($this->url, $this->proposal)->assertUnprocessable()->assertJsonValidationErrors(['destination', 'emergency']);
    $this->assertDatabaseCount('reservations', 0);
});

it('uses the existing assignment and approval routes without exposing or changing linked receipt fields', function (): void {
    $this->actingAs($this->staff)->postJson($this->url, $this->proposal)->assertRedirect();
    $reservation = Reservation::sole();
    $this->vehicle->update(['lto_vehicle_category' => 'M1', 'transmission_type' => 'automatic']);
    $driver = Driver::create([
        'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => 'SYN-CL1-LICENSE',
        'license_class' => 'Professional', 'clutch_authorization' => 'AT', 'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09170000000', 'email' => 'driver@example.invalid', 'assigned_vehicle_id' => $this->vehicle->id,
        'status' => 'Available',
    ]);
    DriverLicenseCode::create(['driver_id' => $driver->id, 'code' => 'B']);
    $assignment = route('reservation.update', $reservation);
    $pair = ['vehicle_id' => $this->vehicle->id, 'driver_id' => $driver->id];
    $this->putJson($assignment, $pair)->assertUnprocessable()->assertJsonPath('message', 'Driver is not qualified to operate the selected vehicle type.');
    DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => $this->vehicle->vehicle_type]);
    $existing = Reservation::create([
        'reservation_number' => 'SYN-CONFLICT', 'request_type' => 'staff_transport', 'status' => 'Pending',
        'pickup_location' => 'A', 'destination' => 'B', ...$this->proposal, ...$pair,
    ]);
    $this->putJson($assignment, $pair)->assertUnprocessable()->assertJsonPath('message', 'Driver already has a conflicting assignment during the requested schedule.');
    $existing->update(['status' => 'Cancelled']);
    $this->putJson($assignment, $pair + ['request_type' => 'emergency_response', 'patient_name' => 'Injected', 'required_capabilities' => []])
        ->assertOk()->assertJsonPath('reservation.patient_name', null)->assertJsonPath('reservation.status', 'Pending');
    expect($reservation->fresh()->requiredCapabilities()->count())->toBe(4);
    $this->assertDatabaseCount('clinical1_status_outbox', 0);
    config(['clinical1.status_outbox_enabled' => true]);
    $reservation->update(['schedule_date' => today()->subDay()->toDateString()]);
    $this->postJson(route('reservation.approve', $reservation))->assertUnprocessable()
        ->assertJsonPath('message', 'The confirmed Clinic 1 departure must still be in the future.');
    $this->assertDatabaseCount('clinical1_status_outbox', 0);
    $reservation->update(['schedule_date' => $this->proposal['schedule_date']]);
    $this->postJson(route('reservation.approve', $reservation))->assertSuccessful();
    expect($reservation->fresh()->status)->toBe('Approved')
        ->and(DB::table('clinical1_status_outbox')->pluck('status')->all())->toBe(['ACCEPTED']);
    $this->assertDatabaseCount('dispatch', 0);
});

it('binds Fleet route planning to verified coordinates and blocks starting a linked trip after emergency disable', function (): void {
    $this->actingAs($this->staff)->postJson($this->url, $this->proposal)->assertRedirect();
    $reservation = Reservation::sole();
    $driverUser = User::factory()->create(['role' => 'driver', 'status' => 'active']);
    $driver = Driver::create([
        'user_id' => $driverUser->id,
        'first_name' => 'Synthetic', 'last_name' => 'Route Driver', 'license_number' => 'SYN-ROUTE-LICENSE',
        'license_class' => 'Professional', 'clutch_authorization' => 'AT', 'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09170000000', 'email' => 'route-driver@example.invalid', 'assigned_vehicle_id' => $this->vehicle->id,
        'status' => 'Available',
    ]);
    $reservation->update(['status' => 'Approved', 'vehicle_id' => $this->vehicle->id, 'driver_id' => $driver->id]);
    $draft = ['reservation_id' => $reservation->id, 'department' => 'Operations'];
    $this->postJson(route('route-planning.store'), $draft + ['origin_latitude' => 9.1, 'origin_longitude' => 110.1])
        ->assertUnprocessable();
    $this->assertDatabaseCount('route_plans', 0);
    $this->postJson(route('route-planning.store'), $draft)->assertSuccessful();
    $route = RoutePlan::sole();
    expect($route->origin_latitude)->toBe('10.1000000')->and($route->destination_longitude)->toBe('120.2000000');

    $route->update(['status' => 'Ready For Dispatch']);
    $reservation->update(['status' => 'Scheduled']);
    $dispatch = Dispatch::create([
        'dispatch_number' => 'SYN-CL1-DSP', 'reservation_id' => $reservation->id,
        'dispatch_date' => $reservation->schedule_date, 'departure_time' => $reservation->schedule_time,
        'trip_status' => 'Assigned', 'accepted_at' => now(), 'accepted_by' => $driverUser->id,
    ]);
    config(['clinical1.reservation_creation_enabled' => false, 'clinical1.transport_milestones_enabled' => true]);
    $start = route('dispatch.transition', $dispatch);
    $this->postJson($start, ['trip_status' => 'En Route', 'clinic1_milestone' => 'pickup-departure'])->assertUnprocessable()
        ->assertJsonPath('message', 'Clinic 1 reservation operations are disabled.');
    config(['clinical1.reservation_creation_enabled' => true, 'clinical1.transport_milestones_enabled' => true]);
    $route->update(['destination_latitude' => 11.0]);
    $this->postJson($start, ['trip_status' => 'En Route', 'clinic1_milestone' => 'pickup-departure'])->assertUnprocessable()
        ->assertJsonPath('message', 'Clinic 1 dispatch route no longer matches the verified facilities.');
    expect($dispatch->fresh()->trip_status)->toBe('Assigned');
    $this->assertDatabaseCount('clinical1_status_outbox', 0);

    $route->update(['destination_latitude' => 10.2]);
    $this->vehicle->update(['lto_vehicle_category' => 'M1', 'transmission_type' => 'automatic']);
    DriverLicenseCode::create(['driver_id' => $driver->id, 'code' => 'B']);
    DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => $this->vehicle->vehicle_type]);
    $this->actingAs($driverUser)->postJson($start, ['trip_status' => 'En Route'])->assertUnprocessable();
    $departure = ['trip_status' => 'En Route', 'clinic1_milestone' => 'pickup-departure'];
    $this->postJson($start, $departure)->assertUnprocessable()->assertJsonPath(
        'message', 'Integration trips require acceptance by the assigned driver and a passing pre-trip checklist for the assigned vehicle and driver.',
    );
    $dispatch->preTripChecklist()->create([
        'vehicle_id' => $this->vehicle->id, 'driver_id' => $driver->id, 'checked_by' => $driverUser->id,
        'result' => 'passed', 'checked_at' => now(), 'checklist_data' => [],
    ]);
    $this->postJson($start, $departure)->assertSuccessful();
    expect($dispatch->fresh()->trip_status)->toBe('En Route')->and($this->receipt->fresh()->pickup_departed_at)->not->toBeNull();
    $this->postJson($start, $departure)->assertUnprocessable();
    $this->assertDatabaseCount('clinical1_status_outbox', 0);
});

it('blocks campus-only and same-site routes even if their directional pair is configured', function (): void {
    $this->actingAs($this->staff);
    $locations = config('clinical1.external_locations');
    $locations['hospital-verified']['site_ref'] = 'clinic-campus';
    config(['clinical1.external_locations' => $locations]);
    $this->postJson($this->url, $this->proposal)->assertUnprocessable()->assertJsonValidationErrors('external_route');

    $locations['hospital-verified']['zone'] = 'WARD';
    $this->receipt->update(['destination_zone' => 'WARD']);
    config(['clinical1.external_locations' => $locations]);
    $this->postJson($this->url, $this->proposal)->assertUnprocessable()->assertJsonValidationErrors('internal_transfer');
    $this->assertDatabaseCount('reservations', 0);

    $locations['hospital-verified']['zone'] = 'OUTSIDE';
    $locations['hospital-verified']['site_ref'] = 'external-campus';
    $this->receipt->update(['pickup_zone' => 'OUTSIDE', 'destination_zone' => 'ER',
        'location_refs' => ['origin' => 'hospital-verified', 'destination' => 'er-verified']]);
    config(['clinical1.external_locations' => $locations]);
    $this->postJson($this->url, $this->proposal)->assertUnprocessable()->assertJsonValidationErrors('external_route');
    config(['clinical1.verified_routes' => ['hospital-verified>er-verified' => true]]);
    $this->postJson($this->url, $this->proposal)->assertRedirect();
    expect(Reservation::sole()->destination)->toBe('Synthetic ER');
});

it('requires explicit capability evidence and seating on the selected vehicle', function (): void {
    expect(VehicleRequirements::matches($this->receipt, $this->vehicle))->toBeTrue();
    $this->vehicle->update(['capacity' => 1]);
    expect(VehicleRequirements::matches($this->receipt, $this->vehicle))->toBeFalse();
    $this->vehicle->update(['capacity' => 4, 'readiness_status' => 'cleaning']);
    expect(VehicleRequirements::matches($this->receipt, $this->vehicle))->toBeFalse();
    $this->vehicle->update(['readiness_status' => 'ready']);
    $this->vehicle->capabilities()->detach(VehicleCapability::where('slug', 'oxygen_equipment_available')->value('id'));
    expect(VehicleRequirements::matches($this->receipt, $this->vehicle->fresh()))->toBeFalse();
    $this->actingAs($this->staff)->postJson($this->url, $this->proposal)->assertUnprocessable()->assertJsonValidationErrors('vehicle');
});
