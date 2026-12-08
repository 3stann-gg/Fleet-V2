<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\FleetNotification;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Clinical1\ReservationMapping;
use App\Services\Clinical1\StatusEvent;
use App\Services\FleetNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->receipt = DispatchReceipt::factory()->create(['request_ref' => '  synthetic-lifecycle-ref  ', 'priority' => 'ROUTINE']);
    $this->endpoint = 'https://localhost/api/v1/integrations/clinical1/dispatch-requests';
    $this->cancelEndpoint = $this->endpoint.'/'.$this->receipt->external_id.'/cancel';
    $secret = str_repeat('s', 43);
    $this->headers = ['Authorization' => 'Bearer clinical1_test.'.$secret, 'Idempotency-Key' => 'synthetic-lifecycle'];
    config(['clinical1.enabled' => true, 'clinical1.inbound_enabled' => true, 'clinical1.preview_enabled' => true,
        'clinical1.cancellation_enabled' => true, 'clinical1.transport_milestones_enabled' => true,
        'clinical1.inbound_keys' => ['clinical1_test' => [
            'digest' => hash('sha256', $secret), 'expires_at' => now()->addHour()->timestamp, 'revoked' => false,
        ]],
    ]);
    Http::fake();
});

function clinical1LifecycleRecords(DispatchReceipt $receipt, string $dispatchStatus = 'En Route'): array
{
    $driverUser = User::factory()->create(['role' => 'driver', 'status' => 'active']);
    $vehicle = Vehicle::create([
        'plate_number' => 'SYN-4C-01', 'vehicle_type' => 'Service Vehicle', 'brand' => 'Synthetic', 'model' => 'Fixture',
        'year_model' => 2022, 'fuel_type' => 'Diesel', 'capacity' => 4,
        'status' => $dispatchStatus === 'En Route' ? 'On Trip' : 'Available',
        'readiness_status' => $dispatchStatus === 'En Route' ? 'in_use' : 'ready',
    ]);
    $driver = Driver::create([
        'first_name' => 'Synthetic', 'last_name' => 'Driver', 'license_number' => 'SYN-4C-LIC', 'license_class' => 'Professional',
        'contact_number' => '09170000000', 'email' => 'driver@example.invalid', 'assigned_vehicle_id' => $vehicle->id,
        'user_id' => $driverUser->id, 'status' => $dispatchStatus === 'En Route' ? 'On Duty' : 'Available',
    ]);
    $reservation = Reservation::create([
        'reservation_number' => 'SYN-4C-001', 'request_type' => 'patient_transfer', 'status' => 'Scheduled',
        'priority' => 'routine', 'pickup_location' => 'Test pickup', 'destination' => 'Test destination',
        'schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00',
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
    ]);
    $staff = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    DB::table('clinical1_reservation_links')->insert([
        'receipt_id' => $receipt->id, 'reservation_id' => $reservation->id, 'reviewed_by' => $staff->id,
    ]);
    $dispatch = Dispatch::create([
        'dispatch_number' => 'SYN-4C-DSP', 'reservation_id' => $reservation->id,
        'dispatch_date' => $reservation->schedule_date, 'departure_time' => '10:00', 'trip_status' => $dispatchStatus,
        'accepted_at' => now(), 'accepted_by' => $driverUser->id, 'started_at' => now(),
    ]);

    if ($dispatchStatus === 'En Route') {
        $receipt->forceFill(['pickup_departed_at' => $dispatch->started_at])->save();
    }

    return [$driverUser, $vehicle, $driver, $reservation, $staff, $dispatch];
}

it('accepts optional opaque directional references without changing legacy receipts or accepting address or patient data', function (): void {
    $payload = [
        'request_ref' => 'synthetic-external', 'priority' => 'ROUTINE', 'pickup_zone' => 'OUTSIDE',
        'destination_zone' => 'ER', 'needs' => [], 'passenger_count' => 1,
        'location_refs' => ['origin' => 'external-one', 'destination' => 'er-door'],
    ];
    $this->postJson($this->endpoint, $payload + ['address' => 'synthetic'], $this->headers)->assertUnprocessable();
    $this->postJson($this->endpoint, $payload, $this->headers)->assertCreated()->assertJsonPath('status', 'REQUESTED');
    $payload['location_refs'] = array_reverse($payload['location_refs'], true);
    $this->postJson($this->endpoint, $payload, $this->headers)->assertOk()->assertJsonPath('status', 'REQUESTED');
    expect(DispatchReceipt::where('request_ref', 'synthetic-external')->sole()->location_refs)->toBe($payload['location_refs']);
    expect(app(ReservationMapping::class)->assess($this->receipt)['blockers'])->toHaveKey('internal_transfer');
    $this->assertDatabaseCount('reservations', 0);
});

it('keeps cancellation off by default and deterministically acknowledges cancellation before assignment', function (): void {
    $payload = ['request_ref' => $this->receipt->request_ref];
    config(['clinical1.cancellation_enabled' => false]);
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertConflict()
        ->assertJsonPath('code', 'CANCELLATION_DISABLED')->assertJsonPath('disposition', 'BLOCKED')->assertJsonMissingPath('external_id');
    config(['clinical1.cancellation_enabled' => true]);
    $this->postJson($this->cancelEndpoint, $payload, ['Authorization' => ''])->assertUnauthorized();
    $this->postJson($this->cancelEndpoint, ['request_ref' => trim($this->receipt->request_ref)], $this->headers)->assertConflict()
        ->assertJsonPath('code', 'REQUEST_IDENTITY_CONFLICT')->assertJsonPath('disposition', 'BLOCKED')->assertJsonMissingPath('external_id');
    $first = $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertOk()->json();
    expect($first)->toBe(['external_id' => $this->receipt->external_id, 'status' => 'CANCELLED', 'driver_notification' => 'not_required']);
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertOk()->assertExactJson($first);
    expect($this->receipt->fresh()->status)->toBe('REQUESTED')
        ->and($this->receipt->fresh()->cancelled_at)->not->toBeNull()
        ->and(app(ReservationMapping::class)->assess($this->receipt->fresh())['blockers'])->toHaveKey('lifecycle');
    Http::assertNothingSent();
});

it('cancels an approved unassigned reservation without creating an assignment', function (): void {
    [, , , $reservation, , $dispatch] = clinical1LifecycleRecords($this->receipt, 'Pending');
    $dispatch->delete();
    $reservation->update(['status' => 'Approved', 'driver_id' => null, 'vehicle_id' => null]);
    $event = new StatusEvent((string) Str::uuid(), $this->receipt->external_id, 'REQUESTED', 'ACCEPTED');
    DB::table('clinical1_status_outbox')->insert([
        'receipt_id' => $this->receipt->id, 'event_id' => $event->eventId, 'status' => $event->status,
        'body' => $event->body(), 'available_at' => now(),
    ]);
    $this->postJson($this->cancelEndpoint, ['request_ref' => $this->receipt->request_ref], $this->headers)
        ->assertOk()->assertJsonPath('driver_notification', 'not_required');
    expect($reservation->fresh()->status)->toBe('Cancelled');
    $this->assertDatabaseCount('fleet_notifications', 0);
    $this->assertDatabaseHas('clinical1_status_outbox', ['event_id' => $event->eventId, 'failure_code' => 'superseded_by_cancellation']);
    config(['clinical1.status_outbox_enabled' => true]);
    $this->artisan('clinical1:deliver-status', [
        '--reconcile-acknowledged' => $event->eventId,
        '--confirmed-status' => 'ACCEPTED', '--evidence-ref' => 'SYN-CHANGE',
    ])->assertFailed();
    Http::assertNothingSent();
});

it('requires a reason for assigned cancellation and retains a scoped unread driver alert after clearing assignment', function (): void {
    [$driverUser, , , $reservation, , $dispatch] = clinical1LifecycleRecords($this->receipt, 'Assigned');
    $payload = ['request_ref' => $this->receipt->request_ref];
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertUnprocessable();
    $driverUser->forceFill(['status' => 'inactive'])->save();
    $this->postJson($this->cancelEndpoint, $payload + ['reason_code' => 'REQUEST_WITHDRAWN'], $this->headers)->assertConflict();
    expect($dispatch->fresh()->trip_status)->toBe('Assigned');
    $driverUser->forceFill(['status' => 'active'])->save();
    $this->postJson($this->cancelEndpoint, $payload + ['reason_code' => 'REQUEST_WITHDRAWN'], $this->headers)
        ->assertOk()->assertJsonPath('driver_notification', 'queued');
    expect($reservation->fresh()->driver_id)->toBeNull()
        ->and($dispatch->fresh()->trip_status)->toBe('Cancelled');
    $alert = FleetNotification::sole();
    expect($alert->status)->toBe('Unread')->and($alert->user_id)->toBe($driverUser->id)
        ->and(FleetNotificationService::driverOwnsNotification($driverUser, $alert))->toBeTrue();
    $this->postJson($this->cancelEndpoint, $payload + ['reason_code' => 'REQUEST_WITHDRAWN'], $this->headers)->assertOk();
    $this->assertDatabaseCount('fleet_notifications', 1);
});

it('requires the assigned driver to confirm a safe stop before releasing an en-route pair', function (): void {
    [$driverUser, $vehicle, $driver, $reservation, $staff, $dispatch] = clinical1LifecycleRecords($this->receipt);
    $payload = ['request_ref' => $this->receipt->request_ref, 'reason_code' => 'REQUEST_WITHDRAWN'];
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertAccepted()
        ->assertJsonPath('status', 'CANCELLATION_PENDING')->assertJsonPath('driver_notification', 'queued');
    expect($vehicle->fresh()->status)->toBe('On Trip')->and($driver->fresh()->status)->toBe('On Duty')
        ->and($dispatch->fresh()->trip_status)->toBe('En Route')
        ->and($this->receipt->fresh()->cancelled_at)->toBeNull();
    $alert = FleetNotification::sole();
    expect($alert->title)->toBe('Clinic 1 cancellation requested')
        ->and($alert->message)->toContain('Cancellation is pending')
        ->and($alert->status)->toBe('Unread');
    $stop = route('dispatch.clinical1.store', [$dispatch, 'safe-stop']);
    $this->actingAs($staff)->postJson($stop)->assertConflict();
    config(['clinical1.transport_milestones_enabled' => false]);
    $this->withoutVite()->actingAs($driverUser)->get(route('dispatch.clinical1.show', $dispatch))
        ->assertOk()->assertSeeText('Confirm safe stop');
    $this->postJson(route('dispatch.clinical1.store', [$dispatch, 'boarding']))->assertNotFound();
    $this->post($stop)->assertRedirect(route('dispatch'));
    expect($vehicle->fresh()->status)->toBe('Available')->and($driver->fresh()->status)->toBe('Available')
        ->and($dispatch->fresh()->trip_status)->toBe('Cancelled')->and($reservation->fresh()->driver_id)->toBeNull();
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertOk()->assertJsonPath('status', 'CANCELLED');
    $this->assertDatabaseCount('fleet_notifications', 1);
});

it('holds cancellation if provider state is uncertain after a pickup attempt or an expired claim', function (string $status): void {
    $event = new StatusEvent((string) Str::uuid(), $this->receipt->external_id,
        match ($status) {
            'ARRIVED' => 'DISPATCHED', 'DISPATCHED' => 'ACCEPTED', default => 'REQUESTED'
        }, $status);
    DB::table('clinical1_status_outbox')->insert([
        'receipt_id' => $this->receipt->id, 'event_id' => $event->eventId, 'status' => $status, 'body' => $event->body(),
        'attempts' => 1, 'available_at' => now()->addMinute(),
        'claim_token' => $status === 'ACCEPTED' ? (string) Str::uuid() : null,
        'leased_until' => $status === 'ACCEPTED' ? now()->subMinute() : null,
    ]);
    $this->postJson($this->cancelEndpoint, ['request_ref' => $this->receipt->request_ref], $this->headers)
        ->assertConflict()->assertJsonPath('code', 'WEBHOOK_DELIVERY_UNCERTAIN')->assertJsonPath('disposition', 'REVIEW_REQUIRED')
        ->assertJsonPath('external_id', $this->receipt->external_id);
    expect($this->receipt->fresh()->cancelled_at)->toBeNull();
    Http::assertNothingSent();
})->with(['ARRIVED', 'ACCEPTED', 'DISPATCHED']);

it('accepts cancellation after acknowledged pickup arrival and keeps the pair assigned until safe stop', function (): void {
    [$driverUser, $vehicle, $driver, , , $dispatch] = clinical1LifecycleRecords($this->receipt);
    $this->receipt->forceFill(['pickup_arrived_at' => now()])->save();
    $event = new StatusEvent((string) Str::uuid(), $this->receipt->external_id, 'DISPATCHED', 'ARRIVED');
    DB::table('clinical1_status_outbox')->insert([
        'receipt_id' => $this->receipt->id, 'event_id' => $event->eventId, 'status' => 'ARRIVED',
        'body' => $event->body(), 'available_at' => now(), 'attempts' => 1, 'delivered_at' => now(),
    ]);
    $payload = ['request_ref' => $this->receipt->request_ref, 'reason_code' => 'REQUEST_WITHDRAWN'];
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertAccepted()->assertJsonPath('status', 'CANCELLATION_PENDING');
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertAccepted();
    expect($vehicle->fresh()->status)->toBe('On Trip')->and($driver->fresh()->status)->toBe('On Duty');
    $this->actingAs($driverUser)->postJson(route('dispatch.clinical1.store', [$dispatch, 'boarding']))->assertConflict();
    $this->post(route('dispatch.clinical1.store', [$dispatch, 'safe-stop']))->assertRedirect();
    $this->postJson($this->cancelEndpoint, $payload, $this->headers)->assertOk()->assertJsonPath('status', 'CANCELLED');
    expect($vehicle->fresh()->status)->toBe('Available')->and($driver->fresh()->status)->toBe('Available');
    $this->assertDatabaseCount('fleet_notifications', 1);
    $this->assertDatabaseCount('clinical1_status_outbox', 1);
    Http::assertNothingSent();
});

it('requires explicit pickup arrival before boarding and separately confirms safe patient delivery', function (): void {
    [$driverUser, , , , $staff, $dispatch] = clinical1LifecycleRecords($this->receipt);
    $board = route('dispatch.clinical1.store', [$dispatch, 'boarding']);
    $arrive = route('dispatch.clinical1.store', [$dispatch, 'pickup-arrival']);
    $this->withoutVite()->actingAs($driverUser)->get(route('dispatch.clinical1.show', $dispatch))
        ->assertOk()->assertSeeText('Confirm arrival at pickup')->assertDontSeeText('Confirm patient boarded');
    $this->actingAs($driverUser)->postJson($board)->assertConflict();
    $this->actingAs(User::factory()->create(['role' => 'driver', 'status' => 'active']))->postJson($arrive)->assertForbidden();
    $this->actingAs($staff)->post($arrive)->assertRedirect();
    expect($dispatch->fresh()->arrived_at)->toBeNull()
        ->and($this->receipt->fresh()->pickup_arrived_at)->not->toBeNull();
    $this->postJson($arrive)->assertConflict();
    $this->actingAs($driverUser)->get(route('dispatch.clinical1.show', $dispatch))->assertOk()->assertSeeText('Confirm patient boarded');
    $this->post($board)->assertRedirect();
    $this->postJson($board)->assertConflict();
    $this->postJson($this->cancelEndpoint, ['request_ref' => $this->receipt->request_ref, 'reason_code' => 'REQUEST_WITHDRAWN'], $this->headers)
        ->assertConflict()->assertJsonPath('code', 'PATIENT_BOARDED')->assertJsonPath('disposition', 'BLOCKED');
    $transition = route('dispatch.transition', $dispatch);
    $this->postJson($transition, ['trip_status' => 'Arrived'])->assertUnprocessable();
    $this->postJson($transition, ['trip_status' => 'Arrived', 'clinic1_milestone' => 'destination-arrival'])->assertUnprocessable();
    $this->post(route('dispatch.clinical1.store', [$dispatch, 'destination-departure']))->assertRedirect();
    $this->postJson($transition, ['trip_status' => 'Completed', 'clinic1_milestone' => 'safe-delivery'])->assertUnprocessable();
    $this->post(route('dispatch.clinical1.store', [$dispatch, 'destination-arrival']))->assertRedirect();
    expect($dispatch->fresh()->trip_status)->toBe('Arrived')->and($this->receipt->fresh()->safe_delivered_at)->toBeNull();
    $this->postJson($transition, ['trip_status' => 'Completed'])->assertUnprocessable();
    $this->post(route('dispatch.clinical1.store', [$dispatch, 'safe-delivery']))->assertRedirect();
    expect($dispatch->fresh()->trip_status)->toBe('Completed')->and($this->receipt->fresh()->safe_delivered_at)->not->toBeNull();
    $this->postJson($this->cancelEndpoint, ['request_ref' => $this->receipt->request_ref, 'reason_code' => 'REQUEST_WITHDRAWN'], $this->headers)
        ->assertConflict()->assertJsonPath('code', 'TRANSPORT_COMPLETED');
    $this->actingAs($staff)->postJson($transition, ['trip_status' => 'Cancelled'])->assertUnprocessable();
    $this->assertDatabaseHas('audit_logs', ['user_id' => $driverUser->id, 'description' => 'Confirmed Clinic 1 patient boarding.']);
    expect($this->receipt->fresh()->cancelled_at)->toBeNull();
});
