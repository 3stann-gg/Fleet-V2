<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\TripLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->endpoint = 'https://localhost/api/v1/integrations/clinical1/dispatch-requests';
    $this->secret = str_repeat('s', 43);
    $this->headers = [
        'Authorization' => 'Bearer clinical1_test.'.$this->secret,
        'Idempotency-Key' => 'synthetic-outbox-key',
        'X-Request-ID' => 'synthetic-request-id',
    ];
    $this->payload = [
        'request_ref' => '  Synthetic-Ref.X  ',
        'priority' => 'EMERGENCY',
        'pickup_zone' => 'ER',
        'destination_zone' => 'OUTSIDE',
        'needs' => ['oxygen_support' => true, 'stretcher_required' => false],
        'passenger_count' => 2,
    ];
    config([
        'clinical1.enabled' => true,
        'clinical1.inbound_enabled' => true,
        'clinical1.inbound_keys' => [
            'clinical1_test' => ['digest' => hash('sha256', $this->secret), 'revoked' => false, 'expires_at' => now()->addHour()->timestamp],
        ],
    ]);
    Http::fake();
});

it('fails closed when either inbound flag is disabled', function (string $flag): void {
    config([$flag => false, 'clinical1.status_webhook_enabled' => true, 'clinical1.api_base_url' => 'https://clinic.example.invalid']);
    $this->postJson($this->endpoint, $this->payload, $this->headers)->assertNotFound();
    $this->postJson($this->endpoint.'/eeea563e-39a9-431b-8045-4cadb9ef6711/cancel', [], $this->headers)->assertNotFound();
    $this->assertDatabaseCount(DispatchReceipt::class, 0);
    Http::assertNothingSent();
})->with(['clinical1.enabled', 'clinical1.inbound_enabled']);

it('requires a valid active bearer credential', function (string $change): void {
    match ($change) {
        'missing' => $this->headers['Authorization'] = '',
        'invalid' => $this->headers['Authorization'] = 'Bearer clinical1_test.'.str_repeat('x', 43),
        'unconfigured' => config(['clinical1.inbound_keys' => null]),
        'revoked' => config(['clinical1.inbound_keys.clinical1_test.revoked' => true]),
        'expired' => config(['clinical1.inbound_keys.clinical1_test.expires_at' => now()->timestamp]),
    };

    $this->postJson($this->endpoint, $this->payload, $this->headers)
        ->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
    $this->assertDatabaseCount(DispatchReceipt::class, 0);
})->with(['missing', 'invalid', 'unconfigured', 'revoked', 'expired']);

it('accepts two dedicated keys during rotation and keeps the receipt stable', function (): void {
    $newSecret = str_repeat('n', 43);
    config(['clinical1.inbound_keys.clinical1_rotated' => [
        'digest' => hash('sha256', $newSecret), 'revoked' => false, 'expires_at' => now()->addHour()->timestamp,
    ]]);
    $receipt = $this->postJson($this->endpoint, $this->payload, $this->headers)->assertCreated()->json();

    $this->postJson($this->endpoint, $this->payload, [...$this->headers, 'Authorization' => 'Bearer clinical1_rotated.'.$newSecret])
        ->assertOk()->assertExactJson($receipt);
    config(['clinical1.inbound_keys.clinical1_test.revoked' => true]);
    $this->postJson($this->endpoint, $this->payload, $this->headers)->assertUnauthorized();
});

it('rejects Fleet staff and LOG credentials, and LOG endpoints reject a Clinic 1 key', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $key = ['digest' => hash('sha256', $this->secret), 'revoked' => false, 'expires_at' => now()->addHour()->timestamp];
    config([
        'services.log1.enabled' => true,
        'services.log1.inbound.keys.log1_test' => $key + ['scopes' => ['transport:read']],
        'services.log2.supplier_pickups.status_enabled' => true,
        'services.log2.supplier_pickups.inbound.keys.log2_test' => $key + ['scopes' => ['supplier-pickups:read']],
    ]);
    $this->postJson($this->endpoint, $this->payload)->assertUnauthorized();
    foreach (['log1_test', 'log2_test'] as $otherId) {
        $this->postJson($this->endpoint, $this->payload, [
            'Authorization' => 'Bearer '.$otherId.'.'.$this->secret,
            'X-API-Key' => $otherId.'.'.$this->secret,
        ])->assertUnauthorized();
    }
    foreach (['shipments/demo/transport-status', 'supplier-pickups/demo/transport-status'] as $path) {
        $this->getJson('https://localhost/api/v1/integrations/'.$path, ['X-API-Key' => 'clinical1_test.'.$this->secret])->assertUnauthorized();
    }
});

it('requires actual HTTPS or explicitly trusted forwarding and rate limits failed credentials', function (): void {
    $this->endpoint = str_replace('https://', 'http://', $this->endpoint);
    $this->withServerVariables(['HTTPS' => 'off', 'REMOTE_ADDR' => '192.0.2.10']);
    $headers = [...$this->headers, 'X-Forwarded-Proto' => 'https'];

    $this->postJson($this->endpoint, $this->payload, $headers)->assertBadRequest();
    config(['clinical1.inbound_trusted_proxies' => ['192.0.2.0/24']]);
    $this->postJson($this->endpoint, $this->payload, [...$headers, 'X-Forwarded-Proto' => 'https, http'])->assertBadRequest();
    $this->postJson($this->endpoint, $this->payload, $headers)->assertCreated();

    for ($attempt = 0; $attempt < 28; $attempt++) {
        $this->postJson($this->endpoint, $this->payload, ['X-Forwarded-Proto' => 'https'])->assertUnauthorized();
    }

    $this->postJson($this->endpoint, $this->payload, ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '192.0.2.22'])
        ->assertTooManyRequests()->assertHeader('Retry-After');
});

it('limits authenticated retries across the integration', function (): void {
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->postJson($this->endpoint, [], $this->headers)->assertUnprocessable();
    }
    $this->postJson($this->endpoint, $this->payload, $this->headers)->assertTooManyRequests();
});

it('records the exact reference once and returns a receipt without creating operational work', function (): void {
    $first = $this->postJson($this->endpoint, $this->payload, $this->headers)
        ->assertCreated()->assertJsonPath('status', 'REQUESTED')->json();
    $retryHeaders = [...$this->headers, 'X-Request-ID' => 'different-outbox-attempt-id'];
    $payload = [...$this->payload, 'needs' => array_reverse($this->payload['needs'], true)];
    $this->postJson($this->endpoint, array_reverse($payload, true), $retryHeaders)
        ->assertOk()->assertExactJson($first);

    $receipt = DispatchReceipt::query()->sole();
    expect($receipt->external_id)->toBe($first['external_id'])
        ->and($receipt->request_ref)->toBe($this->payload['request_ref'])
        ->and($receipt->priority)->toBe('EMERGENCY')
        ->and($receipt->needs)->toBe($this->payload['needs']);
    $this->assertDatabaseCount(Reservation::class, 0);
    $this->assertDatabaseCount(Dispatch::class, 0);
    $this->assertDatabaseCount(TripLog::class, 0);
    Http::assertNothingSent();
});

it('normalizes absent and empty needs across retries', function (): void {
    $payload = $this->payload;
    unset($payload['needs']);
    $first = $this->postJson($this->endpoint, $payload, $this->headers)->assertCreated()->json();
    $this->postJson($this->endpoint, [...$payload, 'needs' => []], $this->headers)->assertOk()->assertExactJson($first);
    $this->postJson($this->endpoint, [...$payload, 'needs' => (object) []], $this->headers)->assertOk()->assertExactJson($first);
    expect(DispatchReceipt::query()->sole()->needs)->toBe([]);
});

it('rejects unexpected, patient-identifying, or invalid fields without echoing them', function (array $changes): void {
    $this->postJson($this->endpoint, [...$this->payload, ...$changes], $this->headers)
        ->assertUnprocessable()->assertDontSee('SyntheticPrivateValue')->assertDontSee('patient_name')->assertDontSee('mrn');
    $this->assertDatabaseCount(DispatchReceipt::class, 0);
})->with([
    'extra field' => [['notes' => 'SyntheticPrivateValue']],
    'patient name' => [['patient_name' => 'SyntheticPrivateValue']],
    'medical record number' => [['mrn' => 'SyntheticPrivateValue']],
    'unknown need' => [['needs' => ['patient_name' => 'SyntheticPrivateValue']]],
    'need list' => [['needs' => ['SyntheticPrivateValue']]],
    'null needs' => [['needs' => null]],
    'string flag' => [['needs' => ['oxygen_support' => '1']]],
    'invalid priority' => [['priority' => 'IMMEDIATE']],
    'invalid count' => [['passenger_count' => 0]],
    'large count' => [['passenger_count' => 21]],
    'string count' => [['passenger_count' => '2']],
    'unsupported pickup' => [['pickup_zone' => 'UNKNOWN']],
    'unsupported destination' => [['destination_zone' => 'UNMAPPED']],
    'missing reference' => [['request_ref' => null]],
]);

it('requires JSON and an idempotency key in the header', function (): void {
    $this->post($this->endpoint, $this->payload, $this->headers)->assertUnsupportedMediaType();
    $this->postJson($this->endpoint, $this->payload, ['Authorization' => $this->headers['Authorization']])->assertUnprocessable();
    $this->postJson($this->endpoint.'?notes=unexpected', $this->payload, $this->headers)->assertUnprocessable();
});

it('rejects conflicting reuse and treats case and whitespace differences as distinct references', function (): void {
    $this->postJson($this->endpoint, $this->payload, $this->headers)->assertCreated();
    $this->postJson($this->endpoint, [...$this->payload, 'passenger_count' => 3], $this->headers)->assertConflict();
    $this->postJson($this->endpoint, [...$this->payload, 'request_ref' => 'different-ref'], $this->headers)->assertConflict();

    $next = [...$this->headers, 'Idempotency-Key' => 'different-idempotency-key'];
    $this->postJson($this->endpoint, $this->payload, $next)->assertConflict();
    $this->postJson($this->endpoint, [...$this->payload, 'request_ref' => '  synthetic-ref.x  '], $next)->assertCreated();
    $this->postJson($this->endpoint, [...$this->payload, 'request_ref' => trim($this->payload['request_ref'])],
        [...$this->headers, 'Idempotency-Key' => 'another-idempotency-key'])->assertCreated();
    $this->assertDatabaseCount(DispatchReceipt::class, 3);
});

it('blocks cancellation and keeps the receipt in its original state', function (): void {
    $id = $this->postJson($this->endpoint, $this->payload, $this->headers)->assertCreated()->json('external_id');
    $this->postJson($this->endpoint.'/'.$id.'/cancel', ['request_ref' => $this->payload['request_ref']], $this->headers)
        ->assertConflict();
    expect(DispatchReceipt::query()->sole()->status)->toBe('REQUESTED');
    $this->assertDatabaseCount(Reservation::class, 0);
    $this->assertDatabaseCount(Dispatch::class, 0);
    Http::assertNothingSent();
});
