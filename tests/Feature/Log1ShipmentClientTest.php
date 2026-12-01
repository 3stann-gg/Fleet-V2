<?php

use App\Exceptions\Log1ShipmentException;
use App\Services\Log1ShipmentClient;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function log1ShipmentPayload(array $overrides = []): array
{
    return array_replace([
        'shipment_id' => '9007199254740993',
        'shipment_number' => 'SHP-00284',
        'status' => 'dispatched',
        'eligible_for_fleet' => true,
        'pickup' => ['name' => 'Supplier Dispatch Desk', 'address' => '18 Sample Avenue'],
        'destination' => ['name' => 'Hospital Receiving Dock', 'address' => '42 Sample Road'],
        'is_cold_chain' => false,
        'estimated_delivery_date' => '2026-11-24',
        'po_number' => null,
    ], $overrides);
}

beforeEach(function () {
    config([
        'services.log1.enabled' => true,
        'services.log1.outbound.base_url' => 'https://log1.test/api/v1/integrations',
        'services.log1.outbound.key' => 'fake-log1-outbound-test-key',
    ]);
    Http::preventStrayRequests();
});

it('reads paginated shipments and details with the outbound key and preserves decimal IDs', function () {
    $shipment = log1ShipmentPayload();
    Http::fake([
        'https://log1.test/api/v1/integrations/shipments?*' => Http::response([
            'data' => [$shipment + ['private' => 'should not be exposed']],
            'meta' => ['next_cursor' => 'next opaque page'],
        ]),
        'https://log1.test/api/v1/integrations/shipments/9007199254740993' => Http::response(['data' => $shipment]),
    ]);

    $client = app(Log1ShipmentClient::class);
    expect($client->listShipments(10, 'previous opaque page'))->toBe([
        'data' => [$shipment],
        'meta' => ['next_cursor' => 'next opaque page'],
    ])->and($client->getShipment($shipment['shipment_id']))->toBe($shipment);

    Http::assertSentCount(2);
    Http::assertSent(static function (Request $request): bool {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

        return $request->method() === 'GET'
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('X-API-Key', 'fake-log1-outbound-test-key')
            && $query === ['limit' => '10', 'cursor' => 'previous opaque page'];
    });
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/shipments/9007199254740993')
        && $request->hasHeader('X-API-Key', 'fake-log1-outbound-test-key'));
});

it('accepts an empty list and an ineligible detail with an unresolved address', function () {
    $shipment = log1ShipmentPayload([
        'eligible_for_fleet' => false,
        'pickup' => ['name' => 'Internal Warehouse', 'address' => null],
    ]);
    Http::fake([
        '*shipments?*' => Http::response(['data' => [], 'meta' => ['next_cursor' => null]]),
        '*shipments/9007199254740993' => Http::response(['data' => $shipment]),
    ]);

    $client = app(Log1ShipmentClient::class);
    expect($client->listShipments())->toBe(['data' => [], 'meta' => ['next_cursor' => null]])
        ->and($client->getShipment($shipment['shipment_id']))->toBe($shipment);
});

it('maps upstream failures without propagating an echoed credential', function (int $status, string $code) {
    Http::fake(['*shipments/284' => Http::response([
        'message' => 'echoed fake-log1-outbound-test-key',
    ], $status, ['Location' => 'https://untrusted.test/redirect'])]);

    expect(fn () => app(Log1ShipmentClient::class)->getShipment('284'))->toThrow(
        fn (Log1ShipmentException $exception) => expect($exception->errorCode)->toBe($code)
            ->and($exception->getMessage())->not->toContain('fake-log1-outbound-test-key')
            ->and($exception->getPrevious())->toBeNull(),
    );
    Http::assertSentCount(1);
})->with([
    'invalid credential' => [401, 'SHIPMENT_API_AUTHENTICATION_FAILED'],
    'insufficient scope' => [403, 'SHIPMENT_API_FORBIDDEN'],
    'missing shipment' => [404, 'SHIPMENT_NOT_FOUND'],
    'rate limited' => [429, 'SHIPMENT_API_RATE_LIMITED'],
    'redirect rejected' => [302, 'SHIPMENT_API_UNAVAILABLE'],
]);

it('retries a timeout once then returns a safe unavailable error', function () {
    $sequence = Http::fakeSequence('*shipments?*')
        ->pushFailedConnection('Operation timed out for fake-log1-outbound-test-key')
        ->pushFailedConnection('Operation timed out for fake-log1-outbound-test-key');

    expect(fn () => app(Log1ShipmentClient::class)->listShipments())->toThrow(
        fn (Log1ShipmentException $exception) => expect($exception->errorCode)->toBe('SHIPMENT_API_UNAVAILABLE')
            ->and($exception->getMessage())->not->toContain('fake-log1-outbound-test-key')
            ->and($exception->getPrevious())->toBeNull(),
    );
    expect($sequence->isEmpty())->toBeTrue();
});

it('retries a temporary gateway failure and accepts the second response', function () {
    Http::fakeSequence('*shipments?*')
        ->push([], 503)
        ->push(['data' => [], 'meta' => ['next_cursor' => null]]);

    expect(app(Log1ShipmentClient::class)->listShipments())->toBe(['data' => [], 'meta' => ['next_cursor' => null]]);
    Http::assertSentCount(2);
});

it('sanitizes unexpected transport exceptions', function () {
    Http::fake(static fn () => throw new TransferException('Provider diagnostic with fake-log1-outbound-test-key'));

    expect(fn () => app(Log1ShipmentClient::class)->listShipments())->toThrow(
        fn (Log1ShipmentException $exception) => expect($exception->errorCode)->toBe('SHIPMENT_API_UNAVAILABLE')
            ->and($exception->getMessage())->not->toContain('fake-log1-outbound-test-key')
            ->and($exception->getPrevious())->toBeNull(),
    );
});

it('rejects malformed JSON, invalid contract shapes and mismatched shipment IDs', function () {
    Http::fakeSequence('*shipments/284')
        ->push('{invalid-json', 200, ['Content-Type' => 'application/json'])
        ->push(['data' => log1ShipmentPayload(['shipment_id' => 284])])
        ->push(['data' => log1ShipmentPayload()])
        ->push(['data' => log1ShipmentPayload(['shipment_id' => '284', 'pickup' => ['name' => 'Warehouse', 'address' => null]])]);

    foreach (range(1, 4) as $attempt) {
        expect(fn () => app(Log1ShipmentClient::class)->getShipment('284'))->toThrow(
            fn (Log1ShipmentException $exception) => expect($exception->errorCode)->toBe('SHIPMENT_API_INVALID_RESPONSE'),
        );
    }
    Http::assertSentCount(4);
});

it('does not send either read while disabled', function () {
    config(['services.log1.enabled' => false]);
    Http::fake();

    $client = app(Log1ShipmentClient::class);
    expect(fn () => $client->listShipments())->toThrow(Log1ShipmentException::class, 'LOG 1 integration is disabled.')
        ->and(fn () => $client->getShipment('284'))->toThrow(Log1ShipmentException::class, 'LOG 1 integration is disabled.');
    Http::assertNothingSent();
});

it('rejects an insecure or ambiguous base URL before sending credentials', function (string $url) {
    config(['services.log1.outbound.base_url' => $url]);
    Http::fake();

    expect(fn () => app(Log1ShipmentClient::class)->listShipments())
        ->toThrow(Log1ShipmentException::class, 'LOG 1 shipment API configuration is incomplete.');
    Http::assertNothingSent();
})->with([
    'http://log1.test/api/v1/integrations',
    'https://test-user@log1.test/api/v1/integrations',
    'https://log1.test/api/v1/integrations?redirect=elsewhere',
    'https://log1.test/api/v1/integrations#fragment',
]);
