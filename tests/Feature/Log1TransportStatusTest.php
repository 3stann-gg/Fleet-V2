<?php

use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\TripLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

function log1TransportCredential(): string
{
    return 'log1-test.'.str_repeat('s', 43);
}

function log1TransportUrl(string $shipmentId = '284'): string
{
    return 'https://fleet.test/api/v1/integrations/shipments/'.$shipmentId.'/transport-status';
}

function log1TransportReservation(array $overrides = [], bool $approveLink = true): Reservation
{
    $reservation = Reservation::query()->create(array_replace([
        'reservation_number' => fake()->unique()->bothify('RES-LOG1-#####'),
        'request_type' => 'medical_supply_delivery',
        'shipment_id' => '284',
        'pickup_location' => 'Origin fixture',
        'destination' => 'Destination fixture',
        'schedule_date' => '2026-11-24',
        'schedule_time' => '09:00:00',
        'priority' => 'routine',
        'status' => 'Pending',
        'patient_name' => 'Private fixture',
        'contact_number' => 'Private contact fixture',
    ], $overrides));

    if ($approveLink) {
        config(['services.log1.inbound.shipment_links.'.$reservation->shipment_id => (string) $reservation->id]);
    }

    return $reservation;
}

function log1TransportDispatch(Reservation $reservation, array $overrides = []): Dispatch
{
    return Dispatch::query()->create(array_replace([
        'dispatch_number' => fake()->unique()->bothify('DSP-LOG1-#####'),
        'reservation_id' => $reservation->id,
        'dispatch_date' => '2026-11-24',
        'departure_time' => '09:00:00',
        'trip_status' => 'Pending',
    ], $overrides));
}

beforeEach(function () {
    config([
        'app.timezone' => 'Asia/Manila',
        'services.log1.enabled' => true,
        'services.log1.inbound.keys' => [
            'log1-test' => [
                'digest' => hash('sha256', str_repeat('s', 43)),
                'scopes' => ['transport:read'],
                'expires_at' => now()->addHour()->timestamp,
                'revoked' => false,
            ],
        ],
        'services.log1.inbound.shipment_links' => [],
        'services.log1.inbound.trusted_proxies' => [],
    ]);
    Http::preventStrayRequests();
});

it('does not expose a linked reservation while the integration is disabled', function () {
    config(['services.log1.enabled' => false]);
    log1TransportReservation();
    Http::fake();

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertNotFound()->assertJsonPath('error.code', 'INTEGRATION_UNAVAILABLE')
        ->assertHeaderContains('Cache-Control', 'no-store')->assertHeader('X-Request-ID');
    Http::assertNothingSent();
});

it('leaves the existing shipment selector disconnected even when the foundation is enabled', function () {
    Http::fake();
    $user = User::factory()->create(['role' => 'dispatcher']);

    $this->actingAs($user)->getJson(route('reservation.supply-delivery-shipments'))
        ->assertOk()->assertJsonPath('integration_connected', false)->assertJsonPath('shipments', []);
    Http::assertNothingSent();
});

it('rejects missing, invalid, expired, and revoked credentials with a uniform error', function (string $case) {
    $headers = ['X-API-Key' => log1TransportCredential()];

    match ($case) {
        'missing' => $headers = [],
        'unknown' => $headers = ['X-API-Key' => 'unknown.'.str_repeat('s', 43)],
        'invalid' => $headers = ['X-API-Key' => 'log1-test.'.str_repeat('x', 43)],
        'expired' => config(['services.log1.inbound.keys.log1-test.expires_at' => now()->timestamp]),
        'revoked' => config(['services.log1.inbound.keys.log1-test.revoked' => true]),
    };

    $this->getJson(log1TransportUrl(), $headers)->assertUnauthorized()
        ->assertJsonPath('error.code', 'INVALID_API_KEY')->assertHeader('X-Request-ID');
})->with(['missing', 'unknown', 'invalid', 'expired', 'revoked']);

it('rejects valid credentials without the transport read scope', function () {
    config(['services.log1.inbound.keys.log1-test.scopes' => ['shipments:read']]);

    $response = $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertForbidden()->assertJsonPath('error.code', 'INSUFFICIENT_SCOPE');
    expect($response->json('error.request_id'))->toBe($response->headers->get('X-Request-ID'));
});

it('accepts two scoped keys during rotation and denies the revoked one', function () {
    log1TransportReservation();
    $newSecret = str_repeat('n', 43);
    config(['services.log1.inbound.keys.log1-next' => [
        'digest' => hash('sha256', $newSecret),
        'scopes' => ['transport:read'],
        'expires_at' => now()->addHour()->timestamp,
        'revoked' => false,
    ]]);

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])->assertOk();
    $this->getJson(log1TransportUrl(), ['X-API-Key' => 'log1-next.'.$newSecret])->assertOk();
    config(['services.log1.inbound.keys.log1-test.revoked' => true]);
    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])->assertUnauthorized();
    $this->getJson(log1TransportUrl(), ['X-API-Key' => 'log1-next.'.$newSecret])->assertOk();
});

it('requires TLS and only accepts HTTPS forwarded by a configured proxy', function () {
    log1TransportReservation();
    $url = str_replace('https://', 'http://', log1TransportUrl());
    $headers = ['X-API-Key' => log1TransportCredential(), 'X-Forwarded-Proto' => 'https'];
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
        ->getJson($url, $headers)->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');

    config(['services.log1.inbound.trusted_proxies' => ['192.0.2.0/24']]);
    $this->getJson($url, $headers)->assertOk();
});

it('checks the real peer and a single HTTPS assertion for both status routes', function (string $path, string $namespace) {
    config(['services.log2.supplier_pickups.status_enabled' => true]);
    $url = 'http://fleet.test/api/v1/integrations/'.$path;
    $peer = '192.0.2.10';
    $forwarded = ['X-Forwarded-Proto' => 'https'];

    $this->withServerVariables(['REMOTE_ADDR' => $peer])->getJson($url, $forwarded)
        ->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');
    $other = $namespace === 'log1' ? 'log2.supplier_pickups' : 'log1';
    config(['services.'.$other.'.inbound.trusted_proxies' => [$peer]]);
    $this->getJson($url, $forwarded)->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');
    config(['services.'.$namespace.'.inbound.trusted_proxies' => ['*', '0.0.0.0/0', '::/0', '0.0.0.0/ 0']]);
    $this->getJson($url, $forwarded)->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');
    config(['services.'.$namespace.'.inbound.trusted_proxies' => [$peer]]);
    $this->getJson($url)->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');
    foreach (['http', 'https, http', 'http, https', 'https, https', 'on'] as $proto) {
        $this->getJson($url, ['X-Forwarded-Proto' => $proto])->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');
    }
    $this->getJson($url, ['Forwarded' => 'proto=https'])->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');
    $this->getJson($url, $forwarded)->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_API_KEY');
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.5'])
        ->getJson($url, [...$forwarded, 'X-Forwarded-For' => $peer])->assertBadRequest()->assertJsonPath('error.code', 'HTTPS_REQUIRED');
    $this->getJson(str_replace('http:', 'https:', $url), ['X-Forwarded-Proto' => 'http'])
        ->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_API_KEY');
})->with([
    'LOG1' => ['deliveries/MR-SYNTHETIC/transport-status', 'log1'],
    'LOG2' => ['supplier-pickups/ASN-SYNTHETIC/transport-status', 'log2.supplier_pickups'],
]);

it('logs only sanitized TLS metadata for the matching diagnostic request', function () {
    $nonce = str_repeat('a', 32);
    config(['services.integration_https_probe' => $nonce]);
    $url = str_replace('https:', 'http:', log1TransportUrl());
    Log::shouldReceive('info')->once()->with('LOG 1 integration request', Mockery::on(fn (array $context): bool => ($context['https_probe'] ?? null) === ['remote_addr' => '192.0.2.10', 'https' => '', 'forwarded_proto' => 'https',
        'laravel_is_secure' => true, 'integration_is_secure' => false]
        && ! str_contains(json_encode($context), 'synthetic-secret') && ! str_contains(json_encode($context), $nonce)));
    Log::shouldReceive('info')->once()->with('LOG 1 integration request', Mockery::on(fn (array $context): bool => ! isset($context['https_probe'])));
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
        ->getJson($url, ['X-Forwarded-Proto' => 'https', 'X-Fleet-HTTPS-Probe' => $nonce, 'X-API-Key' => 'synthetic-secret'])
        ->assertBadRequest()->assertDontSee('192.0.2.10')->assertDontSee($nonce);
    $this->getJson($url, ['X-Fleet-HTTPS-Probe' => str_repeat('b', 32)])->assertBadRequest();
});

it('rejects noncanonical shipment IDs before performing a lookup', function (string $shipmentId) {
    $this->getJson(log1TransportUrl($shipmentId), ['X-API-Key' => log1TransportCredential()])
        ->assertBadRequest()->assertJsonPath('error.code', 'INVALID_REQUEST');
})->with(['001', '0', '9223372036854775808', 'SHP-284']);

it('returns the same not found response for missing, unapproved, and non-supply records', function () {
    $headers = ['X-API-Key' => log1TransportCredential()];
    $this->getJson(log1TransportUrl(), $headers)
        ->assertNotFound()->assertJsonPath('error.code', 'TRANSPORT_NOT_FOUND');
    log1TransportReservation(['request_type' => 'staff_transport']);
    $this->getJson(log1TransportUrl(), $headers)
        ->assertNotFound()->assertJsonPath('error.code', 'TRANSPORT_NOT_FOUND');
    log1TransportReservation(['shipment_id' => '285'], approveLink: false);
    $this->getJson(log1TransportUrl('285'), $headers)
        ->assertNotFound()->assertJsonPath('error.code', 'TRANSPORT_NOT_FOUND');
});

it('returns no status for a different reservation using an approved shipment ID', function () {
    $approved = log1TransportReservation();
    $approved->update(['shipment_id' => '285']);
    log1TransportReservation(approveLink: false);

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertNotFound()->assertJsonPath('error.code', 'TRANSPORT_NOT_FOUND');
});

it('rejects malformed shipment-link configuration', function (mixed $links) {
    log1TransportReservation();
    config(['services.log1.inbound.shipment_links' => $links]);

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertNotFound()->assertJsonPath('error.code', 'TRANSPORT_NOT_FOUND');
})->with([
    'invalid JSON' => [null],
    'number instead of a decimal string' => [['284' => 1]],
]);

it('does not treat JSON list positions as approved shipment IDs', function () {
    $booking = log1TransportReservation(['shipment_id' => '1']);
    config(['services.log1.inbound.shipment_links' => [null, (string) $booking->id]]);

    $this->getJson(log1TransportUrl('1'), ['X-API-Key' => log1TransportCredential()])
        ->assertNotFound()->assertJsonPath('error.code', 'TRANSPORT_NOT_FOUND');
});

it('returns a safe correlated error when the integration fails unexpectedly in debug mode', function () {
    config(['app.debug' => true]);
    Log::spy();
    RateLimiter::shouldReceive('hit')->once()->andThrow(new RuntimeException('Sensitive fixture '.log1TransportCredential()));

    $response = $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertServiceUnavailable()->assertHeaderContains('Cache-Control', 'no-store')->assertHeader('X-Request-ID')
        ->assertDontSee(log1TransportCredential(), escape: false);
    $requestId = $response->headers->get('X-Request-ID');
    $response->assertExactJson([
        'error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'Integration is temporarily unavailable.', 'request_id' => $requestId],
    ]);
    Log::shouldHaveReceived('error')->once()->with('LOG 1 integration request failed', [
        'request_id' => $requestId,
        'exception_type' => RuntimeException::class,
    ]);
    Log::shouldNotHaveReceived('error', [Mockery::pattern('/Sensitive fixture/'), Mockery::any()]);
});

it('returns only the transport contract and observes proof independently of completion', function () {
    $this->travelTo(now()->setDate(2026, 11, 24)->setTime(11, 10));
    config(['services.log1.inbound.keys.log1-test.expires_at' => now()->addHour()->timestamp]);
    $reservation = log1TransportReservation(['status' => 'Completed', 'shipment_id' => '9007199254740993']);
    $dispatch = log1TransportDispatch($reservation, ['trip_status' => 'Completed']);
    $headers = ['X-API-Key' => log1TransportCredential()];
    $url = log1TransportUrl('9007199254740993');
    Log::spy();

    $data = [
        'shipment_id' => '9007199254740993',
        'reservation_number' => $reservation->reservation_number,
        'dispatch_number' => $dispatch->dispatch_number,
        'transport_status' => 'completed',
        'is_archived' => false,
        'requested_pickup_at' => '2026-11-24T09:00:00+08:00',
        'delivery_proof_status' => 'pending',
        'proof_recorded_at' => null,
        'as_of' => now()->format(DATE_ATOM),
    ];
    $response = $this->getJson($url, $headers)->assertOk()
        ->assertExactJson(['data' => $data])->assertHeaderContains('Cache-Control', 'no-store');
    Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context) use ($response): bool {
        return $message === 'LOG 1 integration request'
            && array_keys($context) === ['request_id', 'key_id', 'route', 'status', 'duration_ms']
            && $context['key_id'] === 'log1-test'
            && $context['request_id'] === $response->headers->get('X-Request-ID');
    });

    TripLog::query()->create([
        'dispatch_id' => $dispatch->id,
        'start_odometer' => 100,
        'end_odometer' => 120,
        'distance' => 20,
        'fuel_used' => 2,
        'delivery_proof_photo' => 'private/delivery-proof-fixture.jpg',
        'submitted_at' => now(),
    ]);
    $this->getJson($url, $headers)->assertOk()->assertExactJson(['data' => array_replace($data, [
        'delivery_proof_status' => 'recorded',
        'proof_recorded_at' => now()->format(DATE_ATOM),
    ])]);
});

it('maps existing reservation and dispatch states', function (string $reservationStatus, ?string $dispatchStatus, string $expectedStatus) {
    $reservation = log1TransportReservation(['status' => $reservationStatus]);
    if ($dispatchStatus !== null) {
        log1TransportDispatch($reservation, ['trip_status' => $dispatchStatus]);
    }

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertOk()->assertJsonPath('data.transport_status', $expectedStatus);
})->with([
    ['Pending', null, 'pending_approval'],
    ['Approved', null, 'approved'],
    ['Rejected', null, 'rejected'],
    ['Approved', 'Pending', 'awaiting_driver'],
    ['Scheduled', 'Assigned', 'assigned'],
    ['Scheduled', 'En Route', 'en_route'],
    ['Scheduled', 'Arrived', 'arrived'],
    ['Cancelled', 'Cancelled', 'cancelled'],
]);

it('keeps archived reservations readable and disregards archived dispatches', function () {
    $reservation = log1TransportReservation(['status' => 'Approved', 'archived_at' => now()]);
    log1TransportDispatch($reservation, ['archived_at' => now()]);

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertOk()->assertJsonPath('data.transport_status', 'approved')
        ->assertJsonPath('data.is_archived', true)->assertJsonPath('data.dispatch_number', null);
});

it('keeps legacy supply reservations readable when the stored pickup time cannot be resolved', function () {
    log1TransportReservation(['request_type' => 'Supply Delivery', 'schedule_time' => 'invalid']);

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertOk()->assertJsonPath('data.requested_pickup_at', null);
});

it('fails closed on an ambiguous transport link', function (string $conflict) {
    $reservation = log1TransportReservation(['status' => 'Approved']);
    if ($conflict === 'reservation') {
        log1TransportReservation(['status' => 'Approved'], approveLink: false);
    } else {
        log1TransportDispatch($reservation);
        log1TransportDispatch($reservation);
    }

    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertConflict()->assertJsonPath('error.code', 'TRANSPORT_LINK_CONFLICT');
})->with(['reservation', 'dispatch']);

it('rate limits repeated unauthorized requests without using the valid key quota', function () {
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $this->getJson(log1TransportUrl())->assertUnauthorized();
    }

    $this->getJson(log1TransportUrl())->assertTooManyRequests()
        ->assertJsonPath('error.code', 'RATE_LIMITED')->assertHeader('Retry-After');
    $this->getJson(log1TransportUrl(), ['X-API-Key' => log1TransportCredential()])
        ->assertNotFound()->assertJsonPath('error.code', 'TRANSPORT_NOT_FOUND');
});

it('rate limits requests from an authenticated key', function () {
    log1TransportReservation();
    $headers = ['X-API-Key' => log1TransportCredential()];

    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->getJson(log1TransportUrl(), $headers)->assertOk();
    }

    $this->getJson(log1TransportUrl(), $headers)->assertTooManyRequests()
        ->assertJsonPath('error.code', 'RATE_LIMITED')->assertHeader('Retry-After');
});
