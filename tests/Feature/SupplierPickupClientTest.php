<?php

use App\Exceptions\Log1ApiException;
use App\Services\SupplierPickupClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function supplierPickupFixture(array $overrides = []): array
{
    return array_replace([
        'delivery_id' => 'ASN-Test-aB-001',
        'delivery_type' => 'supplier_pickup',
        'asn_number' => 'ASN-Test-aB-001',
        'purchase_order_number' => '000012',
        'status' => 'ready_for_pickup',
        'expected_arrival_date' => '2026-12-31',
        'carrier' => 'Synthetic carrier',
        'tracking_number' => null,
        'supplier' => [
            'name' => 'Synthetic supplier',
            'pickup_address' => '1 Synthetic Road',
            'pickup_location' => 'Warehouse Bay 2',
            'contact_name' => 'Synthetic contact',
            'contact_phone' => null,
        ],
        'destination' => ['facility' => 'Receiving Dock A'],
        'is_cold_chain' => false,
        'status_callback' => ['path' => '/fleet/supplier-pickups/ASN-Test-aB-001/status'],
        'items' => [['sku' => 'SYN-001', 'name' => 'Synthetic supplies', 'quantity' => 18, 'unit' => 'Box']],
    ], $overrides);
}

function supplierPickupPage(array $records = [], int $page = 1, int $perPage = 25, ?int $total = null): array
{
    $total ??= count($records);
    $offset = ($page - 1) * $perPage;

    return [
        'data' => $records,
        'current_page' => $page,
        'per_page' => $perPage,
        'last_page' => max(1, (int) ceil($total / $perPage)),
        'total' => $total,
        'from' => $records === [] ? null : $offset + 1,
        'to' => $records === [] ? null : $offset + count($records),
    ];
}

function supplierPickupTestUrl(int $page = 1, int $perPage = 25): string
{
    return 'https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups?per_page='.$perPage.'&page='.$page;
}

beforeEach(function () {
    config([
        'services.log2.supplier_pickups.enabled' => true,
        'services.log1.enabled' => false,
        'services.log1.outbound.base_url' => 'https://supply.djnrmhs.com/api/v1/integrations',
        'services.log1.outbound.key' => 'synthetic-supplier-test-key',
    ]);
    Http::preventStrayRequests();
});

it('reads a single supplier pickup page independently of LOG 1 and projects its fields', function () {
    $providerRecord = supplierPickupFixture();
    Http::fake([supplierPickupTestUrl() => Http::response(supplierPickupPage([$providerRecord + ['private_field' => 'ignore this']]))]);

    $result = app(SupplierPickupClient::class)->listPickups();

    expect($result['data'])->toBe([$providerRecord + ['scheduling_blockers' => []]])
        ->and($result['total'])->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === supplierPickupTestUrl()
        && $request->method() === 'GET'
        && $request->hasHeader('X-API-Key', 'synthetic-supplier-test-key')
        && ! $request->hasHeader('Authorization'));
});

it('preserves ASN and purchase order strings and ignores upstream URLs when retrieving a page', function () {
    $providerRecord = supplierPickupFixture(['asn_number' => '00001']);
    Http::fake([
        supplierPickupTestUrl(2, 2) => Http::response(supplierPickupPage([$providerRecord], 2, 2, 5) + [
            'next_page_url' => 'https://untrusted.test/fleet/supplier-pickups?page=3',
            'links' => [['url' => 'https://untrusted.test']],
        ]),
    ]);

    $page = app(SupplierPickupClient::class)->listPickups(2, 2);
    expect($page)->toHaveKeys(['data', 'total', 'last_page'])
        ->and($page['data'][0]['asn_number'])->toBe('00001')
        ->and($page['data'][0]['purchase_order_number'])->toBe('000012')
        ->and($page['last_page'])->toBe(3)
        ->and($page)->not->toHaveKey('next_page_url');
    Http::assertSentCount(1);
});

it('accepts an empty Laravel page', function () {
    Http::fake([supplierPickupTestUrl() => Http::response(supplierPickupPage())]);
    expect(app(SupplierPickupClient::class)->listPickups())->toBe([
        'data' => [], 'current_page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1,
    ]);
});

it('preserves nullable fields and flags missing logistics information and unknown cold-chain requirements', function () {
    $pickup = supplierPickupFixture(['supplier' => new stdClass, 'destination' => null, 'is_cold_chain' => null,
        'expected_arrival_date' => null, 'items' => []]);
    Http::fake([supplierPickupTestUrl() => Http::response(supplierPickupPage([$pickup]))]);

    $result = app(SupplierPickupClient::class)->listPickups()['data'][0];

    expect($result['supplier']['contact_name'])->toBeNull()
        ->and($result['supplier']['contact_phone'])->toBeNull()
        ->and($result['tracking_number'])->toBeNull()
        ->and($result['scheduling_blockers'])->toContain(
            'Supplier information is missing.',
            'Pickup address or location is missing.',
            'Destination facility is missing.',
            'Expected arrival date is missing.',
            'Item information is missing.',
            'Cold-chain requirements are unconfirmed.',
        );
});

it('flags cold chain and a status other than ready for pickup', function () {
    $pickup = supplierPickupFixture(['status' => 'cancelled', 'is_cold_chain' => true]);
    Http::fake([supplierPickupTestUrl() => Http::response(supplierPickupPage([$pickup]))]);
    expect(app(SupplierPickupClient::class)->listPickups()['data'][0]['scheduling_blockers'])
        ->toBe(['HIMS has not marked this ASN ready for pickup.', 'Cold-chain vehicle suitability and handling must be verified.']);
});

it('rejects malformed supplier pickups with a sanitized exception', function (array $overrides) {
    Http::fake([supplierPickupTestUrl() => Http::response(supplierPickupPage([supplierPickupFixture($overrides)]))]);
    expect(fn () => app(SupplierPickupClient::class)->listPickups())->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe('SUPPLIER_PICKUP_API_INVALID_RESPONSE'),
    );
})->with([
    'wrong feed' => [['delivery_type' => 'department_delivery']],
    'numeric ASN' => [['asn_number' => 12]],
    'blank PO' => [['purchase_order_number' => ' ']],
    'invalid arrival date' => [['expected_arrival_date' => '2026-02-30']],
    'invalid cold chain' => [['is_cold_chain' => 'false']],
    'invalid supplier' => [['supplier' => []]],
    'invalid callback' => [['status_callback' => ['path' => 42]]],
    'invalid quantity' => [['items' => [['sku' => 'SYN-001', 'name' => 'Synthetic supplies', 'quantity' => -1, 'unit' => 'Box']]]],
]);

it('rejects invalid Laravel pagination and repeated ASNs safely', function (array $response) {
    Http::fake([supplierPickupTestUrl() => Http::response($response)]);
    expect(fn () => app(SupplierPickupClient::class)->listPickups())->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe('SUPPLIER_PICKUP_API_INVALID_RESPONSE'),
    );
})->with([
    'missing pagination' => [['data' => []]],
    'missing last page' => [array_diff_key(supplierPickupPage(), ['last_page' => null])],
    'wrong page size' => [supplierPickupPage(perPage: 20)],
    'invalid empty page range' => [array_replace(supplierPickupPage(), ['from' => 1])],
    'repeated ASN' => [supplierPickupPage([supplierPickupFixture(), supplierPickupFixture(['delivery_id' => 'ASN-Test-other'])])],
]);

it('uses a single request and strips credentials from supplier transport errors', function (int $status, string $code) {
    Http::fake([supplierPickupTestUrl() => Http::response(['message' => 'synthetic-supplier-test-key synthetic contact'], $status, [
        'Location' => 'https://untrusted.test/elsewhere',
    ])]);
    expect(fn () => app(SupplierPickupClient::class)->listPickups())->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe($code)
            ->and($error->getMessage())->not->toContain('synthetic-supplier-test-key', 'synthetic contact'),
    );
    Http::assertSentCount(1);
})->with([
    'unauthorized' => [401, 'LOG1_API_AUTHENTICATION_FAILED'],
    'forbidden' => [403, 'LOG1_API_FORBIDDEN'],
    'redirect' => [302, 'LOG1_API_UNAVAILABLE'],
    'rate limited' => [429, 'LOG1_API_RATE_LIMITED'],
    'unavailable' => [503, 'LOG1_API_UNAVAILABLE'],
]);

it('sends nothing when supplier pickup is disabled or the approved host is not configured', function (array $settings, string $code) {
    config($settings);
    expect(fn () => app(SupplierPickupClient::class)->listPickups())->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe($code),
    );
    Http::assertNothingSent();
})->with([
    'supplier flag disabled even when LOG 1 is enabled' => [
        ['services.log2.supplier_pickups.enabled' => false, 'services.log1.enabled' => true], 'INTEGRATION_DISABLED',
    ],
    'different host' => [
        ['services.log1.outbound.base_url' => 'https://other.test/api/v1/integrations'], 'SUPPLIER_PICKUP_API_NOT_CONFIGURED',
    ],
    'insecure origin' => [
        ['services.log1.outbound.base_url' => 'http://supply.djnrmhs.com/api/v1/integrations'], 'SUPPLIER_PICKUP_API_NOT_CONFIGURED',
    ],
]);

it('rejects invalid page numbers and sizes before making a supplier request', function (int $page, int $perPage) {
    expect(fn () => app(SupplierPickupClient::class)->listPickups($page, $perPage))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([[0, 25], [1, 0], [1, 101]]);

it('reads the exact opaque ASN and accepts dock arrival in the detail endpoint', function (string $asn) {
    $url = 'https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups/'.$asn;
    $pickup = supplierPickupFixture(['asn_number' => $asn, 'status' => 'arrived_at_dock', 'supplier' => null]);
    Http::fake([$url => Http::response(['data' => $pickup])]);

    $detail = app(SupplierPickupClient::class)->getPickup($asn);
    expect($detail['asn_number'])->toBe($asn)
        ->and($detail['purchase_order_number'])->toBe('000012')
        ->and($detail['status'])->toBe('arrived_at_dock')
        ->and($detail['supplier']['contact_phone'])->toBeNull();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url && $request->method() === 'GET'
        && $request->hasHeader('X-API-Key', 'synthetic-supplier-test-key'));
})->with(['ASN-aB-01.2~d', '00001']);

it('rejects invalid ASN path segments before sending', function (string $asn) {
    expect(fn () => app(SupplierPickupClient::class)->getPickup($asn))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with(['', '.', '..', 'ASN!', 'ASN/001', 'ASN%2f001', 'https://untrusted.test', str_repeat('a', 256)]);

it('rejects malformed detail responses and an ASN with a different case', function (?array $payload) {
    Http::fake(['*/fleet/supplier-pickups/ASN-Test-aB-001' => Http::response($payload)]);
    expect(fn () => app(SupplierPickupClient::class)->getPickup('ASN-Test-aB-001'))->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe('SUPPLIER_PICKUP_API_INVALID_RESPONSE'),
    );
})->with([
    'missing data object' => [['items' => []]],
    'array wrapper' => [['data' => [supplierPickupFixture()]]],
    'case mismatch' => [['data' => supplierPickupFixture(['asn_number' => 'ASN-Test-ab-001'])]],
    'malformed record' => [['data' => supplierPickupFixture(['is_cold_chain' => 'true'])]],
]);

it('keeps detail disabled when only polling is enabled', function () {
    config(['services.log2.supplier_pickups.enabled' => false, 'services.log2.supplier_pickups.polling_enabled' => true]);
    expect(fn () => app(SupplierPickupClient::class)->getPickup('ASN-Test-aB-001'))->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe('INTEGRATION_DISABLED'),
    );
    Http::assertNothingSent();
});

it('maps unavailable detail IDs to a safe not-found error', function () {
    Http::fake(['*/fleet/supplier-pickups/ASN-Test-aB-001' => Http::response(['message' => 'private supplier contact'], 404)]);
    expect(fn () => app(SupplierPickupClient::class)->getPickup('ASN-Test-aB-001'))->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe('LOG1_API_NOT_FOUND')
            ->and($error->getMessage())->not->toContain('private supplier contact'),
    );
    Http::assertSentCount(1);
});
