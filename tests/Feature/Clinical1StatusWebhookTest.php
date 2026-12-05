<?php

use App\Exceptions\Clinical1\StatusWebhookFailure;
use App\Services\Clinical1\StatusEvent;
use App\Services\Clinical1\StatusWebhookClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->event = new StatusEvent(
        eventId: 'b22edcae-bc27-4d30-a652-527a2ad71b70',
        externalId: 'a3e7badc-6c7b-4184-ac8a-68b3cdf5f88c',
        previousStatus: 'ACCEPTED',
        status: 'DISPATCHED',
        vehicleRef: 'synthetic-vehicle',
        etaAt: CarbonImmutable::parse('2026-12-05T12:15:00+08:00'),
    );
    $this->url = 'https://clinic.example.invalid/api/v1/integrations/vrds/webhooks/dispatch-status';
    config(['clinical1.enabled' => true, 'clinical1.status_webhook_enabled' => true,
        'clinical1.api_base_url' => 'https://clinic.example.invalid',
        'clinical1.webhook_api_key' => 'synthetic-clinic-api-key',
        'clinical1.webhook_signing_secret' => 'synthetic-signing-secret']);
    Http::preventStrayRequests();
});

it('signs the exact transmitted bytes and reuses the signed event identity on retries', function (): void {
    Http::fake([$this->url => Http::sequence()
        ->pushStatus(503)
        ->push(['success' => true, 'data' => ['status' => 'DISPATCHED'], 'request_id' => 'synthetic-request-id'])]);

    $client = app(StatusWebhookClient::class);
    $this->freezeTime();
    expect(fn () => $client->deliver($this->event))->toThrow(StatusWebhookFailure::class, 'HTTP 503');
    Http::assertSentCount(1);

    $this->travel(3)->seconds();
    $client->deliver($this->event);
    Http::assertSentCount(2);

    [[$first], [$second]] = Http::recorded()->all();
    $expected = '{"event_id":"b22edcae-bc27-4d30-a652-527a2ad71b70","external_id":"a3e7badc-6c7b-4184-ac8a-68b3cdf5f88c","status":"DISPATCHED","vehicle_ref":"synthetic-vehicle","eta_at":"2026-12-05T04:15:00+00:00"}';
    foreach ([$first, $second] as $request) {
        $timestamp = $request->header('X-Webhook-Timestamp')[0];
        expect($request->url())->toBe($this->url)->and($request->method())->toBe('POST')
            ->and($request->body())->toBe($expected)
            ->and(ctype_digit($timestamp))->toBeTrue()
            ->and($request->hasHeader('Content-Type', 'application/json'))->toBeTrue()
            ->and($request->hasHeader('X-Partner-Code', 'vrds'))->toBeTrue()
            ->and($request->hasHeader('X-Integration-Key', 'synthetic-clinic-api-key'))->toBeTrue()
            ->and($request->hasHeader('X-Webhook-Signature', hash_hmac('sha256', $timestamp.'.'.$expected, 'synthetic-signing-secret')))->toBeTrue()
            ->and($request->hasHeader('Authorization'))->toBeFalse()
            ->and($request->hasHeader('X-Event-Id'))->toBeFalse();
    }
    expect((int) $second->header('X-Webhook-Timestamp')[0] - (int) $first->header('X-Webhook-Timestamp')[0])->toBe(3);
});

it('refuses delivery when disabled, misconfigured or pointed somewhere other than an HTTPS origin', function (string $setting, mixed $value): void {
    Http::fake();
    config([$setting => $value]);

    expect(fn () => app(StatusWebhookClient::class)->deliver($this->event))->toThrow(StatusWebhookFailure::class);
    Http::assertNothingSent();
})->with([
    ['clinical1.enabled', false], ['clinical1.status_webhook_enabled', false],
    ['clinical1.api_base_url', 'http://clinic.example.invalid'],
    ['clinical1.api_base_url', 'https://clinic.example.invalid/extra'],
    ['clinical1.api_base_url', 'https://name@clinic.example.invalid'],
    ['clinical1.webhook_signing_secret', ''], ['clinical1.webhook_api_key', "bad\r\nheader"],
]);

it('refuses a different HTTPS host in production before transmitting credentials', function (): void {
    Http::fake();
    $this->app->instance('env', 'production');

    expect(fn () => app(StatusWebhookClient::class)->deliver($this->event))->toThrow(StatusWebhookFailure::class, 'approved production origin');
    Http::assertNothingSent();
});

it('rejects redirects, permanent response errors and invalid acknowledgements safely', function (int $code, mixed $payload, bool $retryable): void {
    Http::fake([$this->url => Http::response($payload, $code, ['Location' => 'https://redirect.example.invalid/'])]);

    try {
        app(StatusWebhookClient::class)->deliver($this->event);
        $this->fail('Expected an unsuccessful webhook delivery.');
    } catch (StatusWebhookFailure $failure) {
        expect($failure->retryable)->toBe($retryable)
            ->and($failure->getMessage())->not->toContain('sensitive-upstream-body')
            ->and($failure->getPrevious())->toBeNull();
    }

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $this->url);
})->with([
    [301, 'sensitive-upstream-body', false], [401, 'sensitive-upstream-body', false],
    [409, 'sensitive-upstream-body', false], [429, 'sensitive-upstream-body', true],
    [200, 'sensitive-upstream-body', false],
    [200, ['success' => true, 'data' => ['status' => 'ACCEPTED'], 'request_id' => 'bad-state'], false],
]);

it('marks a mocked connection failure retryable without exposing the transport exception', function (): void {
    Http::fake([$this->url => Http::failedConnection()]);

    try {
        app(StatusWebhookClient::class)->deliver($this->event);
        $this->fail('Expected a connection failure.');
    } catch (StatusWebhookFailure $failure) {
        expect($failure->retryable)->toBeTrue()
            ->and($failure->getMessage())->toBe('Clinical 1 webhook connection failed.')
            ->and($failure->getPrevious())->toBeNull();
    }
});

it('rejects unsupported, repeated or skipped lifecycle transitions', function (string $from, string $to): void {
    expect(fn () => new StatusEvent($this->event->eventId, $this->event->externalId, $from, $to))
        ->toThrow(InvalidArgumentException::class);
})->with([
    ['REQUESTED', 'DISPATCHED'], ['ACCEPTED', 'ACCEPTED'], ['ARRIVED', 'CANCELLED'],
    ['COMPLETED', 'CANCELLED'], ['CANCELLED', 'ACCEPTED'], ['ACCEPTED', 'UNKNOWN'],
]);
