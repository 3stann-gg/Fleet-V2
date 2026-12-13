<?php

use App\Exceptions\Clinical1\StatusWebhookFailure;
use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Clinical1\ActivationConfiguration;
use App\Services\Clinical1\ReservationMapping;
use App\Services\Clinical1\StatusEvent;
use App\Services\Clinical1\StatusOutbox;
use App\Services\Clinical1\StatusWebhookClient;
use App\Services\DispatchAssignmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->receipt = DispatchReceipt::factory()->create(['request_ref' => 'synthetic-safeguard-ref']);
    $this->endpoint = 'https://localhost/api/v1/integrations/clinical1/dispatch-requests';
    $secret = str_repeat('g', 43);
    $this->headers = ['Authorization' => 'Bearer clinical1_test.'.$secret, 'Idempotency-Key' => 'synthetic-safeguard'];
    $this->inboundKeys = ['clinical1_test' => [
        'digest' => hash('sha256', $secret), 'expires_at' => now()->addHour()->timestamp, 'revoked' => false,
    ]];
    $this->delivery = [
        'clinical1.enabled' => true, 'clinical1.status_outbox_enabled' => true, 'clinical1.status_webhook_enabled' => true,
        'clinical1.api_base_url' => 'https://clinic.example.invalid', 'clinical1.webhook_api_key' => 'synthetic-key',
        'clinical1.webhook_signing_secret' => 'synthetic-signing-secret',
    ];
    $this->outbox = app(StatusOutbox::class);
    $this->client = app(StatusWebhookClient::class);
});

/** Insert an already-acknowledged lifecycle status so later milestones have their durable predecessor. */
function clinical1SafeguardDeliveredStatus(DispatchReceipt $receipt, string $previous, string $status): void
{
    $event = new StatusEvent((string) Str::uuid(), $receipt->external_id, $previous, $status);
    DB::table('clinical1_status_outbox')->insert([
        'receipt_id' => $receipt->id, 'event_id' => $event->eventId, 'status' => $status, 'body' => $event->body(),
        'attempts' => 1, 'available_at' => now(), 'delivered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/**
 * Capture BOARDING and COMPLETED behind acknowledged ACCEPTED, DISPATCHED and ARRIVED events.
 *
 * @return array{boarding: stdClass, completed: stdClass}
 */
function clinical1SafeguardBoardingAndCompletion(DispatchReceipt $receipt, StatusOutbox $outbox): array
{
    clinical1SafeguardDeliveredStatus($receipt, 'REQUESTED', 'ACCEPTED');
    clinical1SafeguardDeliveredStatus($receipt, 'ACCEPTED', 'DISPATCHED');
    clinical1SafeguardDeliveredStatus($receipt, 'DISPATCHED', 'ARRIVED');
    $receipt->forceFill([
        'pickup_departed_at' => now(), 'pickup_arrived_at' => now(), 'boarded_at' => now(),
        'destination_departed_at' => now(), 'safe_delivered_at' => now(),
    ])->save();
    $outbox->recordBoarding($receipt);
    $outbox->recordSafeDelivery($receipt);

    return [
        'boarding' => DB::table('clinical1_status_outbox')->where('status', 'BOARDING')->sole(),
        'completed' => DB::table('clinical1_status_outbox')->where('status', 'COMPLETED')->sole(),
    ];
}

/** @return array{User, Vehicle, Driver, Reservation, Dispatch} */
function clinical1SafeguardEnRouteTrip(DispatchReceipt $receipt): array
{
    $driverUser = User::factory()->create(['role' => 'driver', 'status' => 'active']);
    $vehicle = Vehicle::create([
        'plate_number' => 'SYN-GUARD-01', 'vehicle_type' => 'Service Vehicle', 'brand' => 'Synthetic', 'model' => 'Fixture',
        'year_model' => 2022, 'fuel_type' => 'Diesel', 'capacity' => 4, 'status' => 'On Trip', 'readiness_status' => 'in_use',
    ]);
    $driver = Driver::create([
        'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => 'SYN-GUARD-LIC', 'license_class' => 'Professional',
        'contact_number' => '09170000000', 'email' => 'guard-driver@example.invalid', 'assigned_vehicle_id' => $vehicle->id,
        'user_id' => $driverUser->id, 'status' => 'On Duty',
    ]);
    $reservation = Reservation::create([
        'reservation_number' => 'SYN-GUARD-001', 'request_type' => 'patient_transfer', 'status' => 'Scheduled',
        'priority' => 'routine', 'pickup_location' => 'Test pickup', 'destination' => 'Test destination',
        'schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00',
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);
    DB::table('clinical1_reservation_links')->insert([
        'receipt_id' => $receipt->id, 'reservation_id' => $reservation->id,
        'reviewed_by' => User::factory()->create(['role' => 'dispatcher', 'status' => 'active'])->id,
    ]);
    $dispatch = Dispatch::create([
        'dispatch_number' => 'SYN-GUARD-DSP', 'reservation_id' => $reservation->id,
        'dispatch_date' => $reservation->schedule_date, 'departure_time' => '10:00', 'trip_status' => 'En Route',
        'accepted_at' => now(), 'accepted_by' => $driverUser->id, 'started_at' => now(),
    ]);
    $receipt->forceFill(['pickup_departed_at' => $dispatch->started_at])->save();

    return [$driverUser, $vehicle, $driver, $reservation, $dispatch];
}

it('keeps receipt-only intake working with every operational switch off', function (): void {
    Http::fake();
    config(['clinical1.enabled' => true, 'clinical1.inbound_enabled' => true, 'clinical1.preview_enabled' => true,
        'clinical1.inbound_keys' => $this->inboundKeys]);
    $payload = ['request_ref' => 'synthetic-receipt-only', 'priority' => 'ROUTINE', 'pickup_zone' => 'ER',
        'destination_zone' => 'OUTSIDE', 'needs' => [], 'passenger_count' => 1,
        'location_refs' => ['origin' => 'SYN-unapproved-origin', 'destination' => 'SYN-unapproved-destination']];

    $created = $this->postJson($this->endpoint, $payload, $this->headers)->assertCreated()->assertJsonPath('status', 'REQUESTED')->json();
    $this->postJson($this->endpoint, $payload, $this->headers)->assertOk()->assertExactJson($created);
    $this->postJson($this->endpoint.'/'.$created['external_id'].'/cancel', ['request_ref' => 'synthetic-receipt-only'], $this->headers)
        ->assertConflict()->assertJsonPath('code', 'CANCELLATION_DISABLED')->assertJsonPath('disposition', 'BLOCKED');
    $this->withoutVite()->actingAs(User::factory()->create(['role' => 'dispatcher', 'status' => 'active']))
        ->get(route('reservation.clinical1-transport.show', $created['external_id']))->assertOk();

    expect(ActivationConfiguration::conflicts())->toBe([])
        ->and($this->outbox->deliveryEnabled())->toBeFalse();
    $this->artisan('clinical1:deliver-status')->expectsOutput('Clinic 1 outbound status delivery is disabled.')->assertSuccessful();
    $this->artisan('clinical1:deliver-status --diagnose')->expectsOutputToContain('No incompatible Clinic 1 activation flags.')
        ->assertSuccessful();
    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('clinical1_reservation_links', 0);
    $this->assertDatabaseCount('clinical1_status_outbox', 0);
    Http::assertNothingSent();
});

it('fails closed for new operational activation when delivery approvals do not match', function (string $approval, string $code): void {
    Http::fake();
    config([...$this->delivery, 'clinical1.reservation_creation_enabled' => true, 'clinical1.transport_milestones_enabled' => true,
        $approval => true]);
    $reservation = Reservation::create([
        'reservation_number' => 'SYN-GUARD-PENDING', 'request_type' => 'patient_transfer', 'status' => 'Pending',
        'priority' => 'routine', 'pickup_location' => 'Test pickup', 'destination' => 'Test destination',
        'schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00',
    ]);
    DB::table('clinical1_reservation_links')->insert([
        'receipt_id' => $this->receipt->id, 'reservation_id' => $reservation->id, 'reviewed_by' => User::factory()->create()->id,
    ]);
    $event = new StatusEvent((string) Str::uuid(), $this->receipt->external_id, 'REQUESTED', 'ACCEPTED');
    DB::table('clinical1_status_outbox')->insert([
        'receipt_id' => $this->receipt->id, 'event_id' => $event->eventId, 'status' => 'ACCEPTED', 'body' => $event->body(),
        'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(ActivationConfiguration::conflicts())->toHaveKey($code)
        ->and($this->outbox->deliveryEnabled())->toBeFalse()
        ->and($this->outbox->deliverNext($this->client))->toBeFalse()
        ->and(fn () => ReservationMapping::assertOperationsEnabled($reservation->fresh()))
        ->toThrow(RuntimeException::class, 'approvals match')
        ->and(app(ReservationMapping::class)->assess($this->receipt->fresh())['blockers'])->toHaveKey('activation_configuration');
    $this->artisan('clinical1:deliver-status')->expectsOutputToContain($code)->assertFailed();
    $this->artisan('clinical1:deliver-status --diagnose')->expectsOutputToContain($code)
        ->expectsOutputToContain('incompatible_configuration')->assertFailed();

    $stored = DB::table('clinical1_status_outbox')->where('event_id', $event->eventId)->sole();
    expect($stored->body)->toBe($event->body())
        ->and($stored->attempts)->toBe(0)
        ->and($stored->delivered_at)->toBeNull()
        ->and($stored->failed_at)->toBeNull();
    Http::assertNothingSent();
})->with([
    'lifecycle without boarding' => ['clinical1.lifecycle_delivery_approved', 'boarding_delivery_required'],
    'boarding without lifecycle' => ['clinical1.boarding_delivery_approved', 'lifecycle_delivery_required'],
]);

it('diagnoses a BOARDING event held by disabled boarding delivery and the COMPLETED event behind it', function (): void {
    Http::fake();
    config($this->delivery);
    ['boarding' => $boarding] = clinical1SafeguardBoardingAndCompletion($this->receipt, $this->outbox);

    expect(collect($this->outbox->heldEvents())->pluck('reason', 'status')->all())->toBe([
        'BOARDING' => 'boarding_delivery_disabled',
        'COMPLETED' => 'predecessor_pending:BOARDING',
    ]);
    $this->artisan('clinical1:deliver-status --diagnose')
        ->expectsOutputToContain('boarding_delivery_disabled')
        ->expectsOutputToContain('predecessor_pending:BOARDING')
        ->expectsOutputToContain('Provider boarding receiver support is not verified by configuration.')
        ->assertSuccessful();

    config(['clinical1.lifecycle_delivery_approved' => true]);
    expect(fn () => $this->client->deliverBoarding($boarding->body, $boarding->event_id))
        ->toThrow(StatusWebhookFailure::class, 'boarding delivery is disabled');
    Http::assertNothingSent();
});

it('releases COMPLETED only after a valid boarding acknowledgement and sends each event once', function (): void {
    $this->freezeTime();
    config([...$this->delivery, 'clinical1.lifecycle_delivery_approved' => true, 'clinical1.boarding_delivery_approved' => true]);
    ['boarding' => $boarding, 'completed' => $completed] = clinical1SafeguardBoardingAndCompletion($this->receipt, $this->outbox);
    $boardingAck = ['success' => true, 'data' => ['event_type' => 'PATIENT_BOARDED', 'event_id' => $boarding->event_id], 'request_id' => 'synthetic-boarding'];
    Http::fakeSequence()->pushStatus(503)->push($boardingAck)
        ->push(['success' => true, 'data' => ['status' => 'COMPLETED'], 'request_id' => 'synthetic-completed']);

    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeFalse()
        ->and(collect($this->outbox->heldEvents())->pluck('reason', 'status')->all())->toBe([
            'BOARDING' => 'retry_scheduled', 'COMPLETED' => 'predecessor_pending:BOARDING',
        ]);
    $this->travel(31)->seconds();
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeFalse();

    $this->outbox->recordBoarding($this->receipt);
    expect($this->outbox->deliverNext($this->client))->toBeFalse()
        ->and(DB::table('clinical1_status_outbox')->where('status', 'BOARDING')->count())->toBe(1)
        ->and(DB::table('clinical1_status_outbox')->whereNull('delivered_at')->count())->toBe(0)
        ->and($this->outbox->heldEvents())->toBe([]);
    Http::assertSentCount(3);
    [[$first], [$replay], [$completion]] = Http::recorded()->all();
    expect($first->url())->toBe('https://clinic.example.invalid/api/v1/integrations/vrds/webhooks/transport-events')
        ->and($first->body())->toBe($boarding->body)
        ->and($replay->body())->toBe($boarding->body)
        ->and($completion->url())->toBe('https://clinic.example.invalid/api/v1/integrations/vrds/webhooks/dispatch-status')
        ->and($completion->body())->toBe($completed->body);
});

it('keeps COMPLETED held after an uncertain boarding delivery until evidence-based reconciliation', function (): void {
    config([...$this->delivery, 'clinical1.lifecycle_delivery_approved' => true, 'clinical1.boarding_delivery_approved' => true]);
    ['boarding' => $boarding, 'completed' => $completed] = clinical1SafeguardBoardingAndCompletion($this->receipt, $this->outbox);
    Http::fakeSequence()
        ->push(['success' => true, 'data' => ['event_type' => 'PATIENT_BOARDED', 'event_id' => (string) Str::uuid()], 'request_id' => 'synthetic-mismatch'])
        ->push(['success' => true, 'data' => ['status' => 'COMPLETED'], 'request_id' => 'synthetic-completed']);

    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and(DB::table('clinical1_status_outbox')->where('id', $boarding->id)->value('failure_code'))->toBe('reconciliation_required')
        ->and($this->outbox->deliverNext($this->client))->toBeFalse()
        ->and(collect($this->outbox->heldEvents())->pluck('reason', 'status')->all())->toBe(['COMPLETED' => 'predecessor_failed:BOARDING']);

    expect(fn () => $this->outbox->reconcileAcknowledged($boarding->event_id, 'BOARDING', 'not valid evidence'))
        ->toThrow(ValidationException::class)
        ->and($this->outbox->reconcileAcknowledged($boarding->event_id, 'ARRIVED', 'SYN-CHANGE'))->toBeFalse()
        ->and($this->outbox->reconcileAcknowledged($completed->event_id, 'COMPLETED', 'SYN-CHANGE'))->toBeFalse();
    Http::assertSentCount(1);

    $this->artisan('clinical1:deliver-status', [
        '--reconcile-acknowledged' => $boarding->event_id, '--confirmed-status' => 'BOARDING', '--evidence-ref' => 'SYN-CHANGE',
    ])->assertSuccessful();
    $this->assertDatabaseHas('audit_logs', ['action' => 'Reconciled', 'description' => "Reconciled Clinic 1 status event {$boarding->event_id}."]);
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and(DB::table('clinical1_status_outbox')->where('id', $completed->id)->value('delivered_at'))->not->toBeNull();
    Http::assertSentCount(2);
});

it('refuses to mark an untried BOARDING event acknowledged', function (): void {
    Http::fake();
    config($this->delivery);
    ['boarding' => $boarding, 'completed' => $completed] = clinical1SafeguardBoardingAndCompletion($this->receipt, $this->outbox);
    $arguments = ['--reconcile-acknowledged' => $boarding->event_id, '--confirmed-status' => 'BOARDING', '--evidence-ref' => 'SYN-CHANGE'];

    expect($this->outbox->reconcileAcknowledged($boarding->event_id, 'BOARDING', 'SYN-CHANGE'))->toBeFalse();
    DB::table('clinical1_status_outbox')->where('id', $boarding->id)->update(['failed_at' => now(), 'failure_code' => 'reconciliation_required']);
    expect($this->outbox->reconcileAcknowledged($boarding->event_id, 'BOARDING', 'SYN-CHANGE'))->toBeFalse();
    $this->artisan('clinical1:deliver-status', $arguments)->assertFailed();

    expect(DB::table('clinical1_status_outbox')->whereIn('id', [$boarding->id, $completed->id])->whereNotNull('delivered_at')->count())->toBe(0);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'Reconciled']);
    Http::assertNothingSent();
});

it('keeps pending cancellation and safe-stop actions available under an incompatible configuration', function (): void {
    Http::fake();
    config(['clinical1.enabled' => true, 'clinical1.inbound_enabled' => true, 'clinical1.cancellation_enabled' => true,
        'clinical1.transport_milestones_enabled' => true, 'clinical1.lifecycle_delivery_approved' => true,
        'clinical1.inbound_keys' => $this->inboundKeys]);
    [$driverUser, $vehicle, $driver, $reservation, $dispatch] = clinical1SafeguardEnRouteTrip($this->receipt);
    $cancel = $this->endpoint.'/'.$this->receipt->external_id.'/cancel';
    $payload = ['request_ref' => 'synthetic-safeguard-ref', 'reason_code' => 'REQUEST_WITHDRAWN'];

    expect(ActivationConfiguration::isCompatible())->toBeFalse();
    $this->postJson($cancel, $payload, $this->headers)->assertAccepted()->assertJsonPath('status', 'CANCELLATION_PENDING');
    $this->actingAs($driverUser)->post(route('dispatch.clinical1.store', [$dispatch, 'safe-stop']))->assertRedirect(route('dispatch'));
    $this->postJson($cancel, $payload, $this->headers)->assertOk()->assertJsonPath('status', 'CANCELLED');

    expect($vehicle->fresh()->status)->toBe('Available')
        ->and($driver->fresh()->status)->toBe('Available')
        ->and($dispatch->fresh()->trip_status)->toBe('Cancelled')
        ->and($reservation->fresh()->status)->toBe('Cancelled');
    Http::assertNothingSent();
});

it('lets an active trip confirm its remaining milestones while delivery is withheld', function (): void {
    Http::fake();
    config([...$this->delivery, 'clinical1.transport_milestones_enabled' => true, 'clinical1.lifecycle_delivery_approved' => true]);
    [$driverUser, , , , $dispatch] = clinical1SafeguardEnRouteTrip($this->receipt);

    $this->actingAs($driverUser);
    foreach (['pickup-arrival', 'boarding', 'destination-departure', 'destination-arrival', 'safe-delivery'] as $milestone) {
        $this->post(route('dispatch.clinical1.store', [$dispatch, $milestone]))->assertRedirect()->assertSessionHasNoErrors();
    }

    $receipt = $this->receipt->fresh();
    expect($receipt->boarded_at)->not->toBeNull()
        ->and($receipt->safe_delivered_at)->not->toBeNull()
        ->and($dispatch->fresh()->trip_status)->toBe('Completed')
        ->and($this->outbox->deliverNext($this->client))->toBeFalse();
    Http::assertNothingSent();
});

it('leaves ordinary reservations unaffected by an incompatible Clinic 1 configuration', function (): void {
    Http::fake();
    config(['clinical1.enabled' => true, 'clinical1.reservation_creation_enabled' => true, 'clinical1.lifecycle_delivery_approved' => true]);
    $vehicle = Vehicle::create([
        'plate_number' => 'SYN-GUARD-ORD', 'vehicle_type' => 'Service Vehicle', 'lto_vehicle_category' => 'M1', 'brand' => 'Synthetic',
        'model' => 'Ordinary', 'year_model' => 2022, 'fuel_type' => 'Gasoline', 'capacity' => 4, 'transmission_type' => 'automatic',
        'insurance_expiry' => now()->addYear()->toDateString(), 'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $driver = Driver::create([
        'first_name' => 'Ordinary', 'last_name' => 'Driver', 'license_number' => 'SYN-GUARD-ORD-LIC', 'license_class' => 'Professional',
        'clutch_authorization' => 'MT', 'license_expiry' => now()->addYear()->toDateString(), 'contact_number' => '09170000000',
        'email' => 'ordinary-driver@example.invalid', 'assigned_vehicle_id' => $vehicle->id, 'status' => 'Available',
    ]);
    $driver->licenseCodes()->create(['code' => 'B']);
    DriverVehicleQualification::create(['driver_id' => $driver->id, 'vehicle_type' => 'Service Vehicle']);
    $reservation = Reservation::create([
        'reservation_number' => 'SYN-GUARD-ORDINARY', 'request_type' => 'Administrative Trip', 'status' => 'Approved',
        'priority' => 'Normal', 'pickup_location' => 'Hospital', 'destination' => 'Clinic',
        'schedule_date' => today()->addDays(2)->toDateString(), 'schedule_time' => '09:00',
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);

    expect(ActivationConfiguration::isCompatible())->toBeFalse()
        ->and(fn () => ReservationMapping::assertOperationsEnabled($reservation))->not->toThrow(RuntimeException::class);
    $pair = DB::transaction(fn (): array => app(DispatchAssignmentService::class)->validateManualPair($reservation, $vehicle->id, $driver->id));
    expect($pair['vehicle']->id)->toBe($vehicle->id)->and($pair['driver']->id)->toBe($driver->id);
});
