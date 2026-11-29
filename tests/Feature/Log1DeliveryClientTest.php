<?php

use App\Exceptions\Log1ApiException;
use App\Services\Log1DeliveryClient;
use App\Services\Log1HttpClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function log1DeliveryPayload(array $overrides = []): array
{
    return array_replace([
        'delivery_id' => 'MR-20261120-0001',
        'status' => 'ready_for_scheduling',
        'supply_status' => 'issued',
        'department' => 'Emergency',
        'urgency' => 'urgent',
        'required_date' => '2026-11-25',
        'issued_at' => '2026-11-20T02:30:00.000000Z',
        'acknowledged_at' => null,
        'delivery_method' => null,
        'pickup_contact' => null,
        'destination' => [
            'department' => 'Emergency',
            'location' => null,
            'address' => null,
            'contact' => [
                'name' => 'Synthetic Requisition Contact',
                'phone' => '09XXXXXXXXX',
                'role' => 'requisition_requester',
            ],
        ],
        'delivery_time_window' => null,
        'items' => [[
            'sku' => 'SUP-001',
            'name' => 'Sample medical supply',
            'quantity' => 12,
            'unit' => 'piece',
            'pickup_location' => 'Main Hospital / Ground Floor / Central Warehouse',
        ]],
    ], $overrides);
}

function log1DeliveryPage(array $data = [], int $page = 1, int $perPage = 25, ?int $total = null): array
{
    $total ??= count($data);
    $offset = ($page - 1) * $perPage;

    return [
        'data' => $data,
        'current_page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'last_page' => $total === 0 ? 1 : intdiv($total - 1, $perPage) + 1,
        'from' => $data === [] ? null : $offset + 1,
        'to' => $data === [] ? null : $offset + count($data),
    ];
}

function log1DeliveryListUrl(int $page = 1, int $perPage = 25): string
{
    return 'https://log1.test/api/v1/integrations/fleet/deliveries?per_page='.$perPage.'&page='.$page;
}

beforeEach(function () {
    config([
        'services.log1.enabled' => true,
        'services.log1.outbound.base_url' => 'https://log1.test/api/v1/integrations/',
        'services.log1.outbound.key' => 'synthetic-delivery-api-key',
    ]);
    Http::preventStrayRequests();
});

it('normalizes the first delivery page and only exposes numeric pagination metadata', function () {
    $url = log1DeliveryListUrl();
    $firstDelivery = log1DeliveryPayload();
    $secondDelivery = log1DeliveryPayload(['delivery_id' => 'MR-aBc-0002']);
    Http::fake([$url => Http::response(log1DeliveryPage([$firstDelivery, $secondDelivery], total: 40) + [
        'first_page_url' => $url,
        'last_page_url' => 'https://untrusted.test/last',
        'links' => [['url' => 'https://untrusted.test/page', 'label' => 'Next', 'active' => false]],
        'next_page_url' => 'https://untrusted.test/next',
        'path' => 'https://untrusted.test/deliveries',
        'prev_page_url' => null,
    ])]);

    $blockers = ['scheduling_blockers' => ['fleet_eligibility_unconfirmed', 'destination_unresolved']];
    expect(app(Log1DeliveryClient::class)->listDeliveries())
        ->toBe(log1DeliveryPage([$firstDelivery + $blockers, $secondDelivery + $blockers], total: 40));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'GET'
        && $request->hasHeader('Accept', 'application/json')
        && $request->hasHeader('X-API-Key', 'synthetic-delivery-api-key'));
});

it('requests a specific middle or final page with validated numeric query parameters', function (int $page, int $perPage) {
    $delivery = log1DeliveryPayload();
    $url = log1DeliveryListUrl($page, $perPage);
    Http::fake([$url => Http::response(log1DeliveryPage([$delivery], $page, $perPage, total: 201))]);

    $delivery['scheduling_blockers'] = ['fleet_eligibility_unconfirmed', 'destination_unresolved'];
    expect(app(Log1DeliveryClient::class)->listDeliveries(page: $page, perPage: $perPage))
        ->toBe(log1DeliveryPage([$delivery], $page, $perPage, total: 201));
    Http::assertSentCount(1);
})->with([
    'middle page at max page size' => [2, 100],
    'last page at max page size' => [3, 100],
    'last page at minimum page size' => [201, 1],
]);

it('preserves empty result pages and their metadata', function (int $currentPage, int $total) {
    $page = log1DeliveryPage(page: $currentPage, total: $total);
    Http::fake([log1DeliveryListUrl($currentPage) => Http::response($page)]);

    expect(app(Log1DeliveryClient::class)->listDeliveries(page: $currentPage))->toBe($page);
    Http::assertSentCount(1);
})->with([
    'empty feed' => [1, 0],
    'empty page beyond remaining results' => [3, 1],
]);

it('rejects malformed pagination metadata and invalid list records', function (array $page) {
    Http::fake([log1DeliveryListUrl() => Http::response($page)]);

    expect(fn () => app(Log1DeliveryClient::class)->listDeliveries())->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_INVALID_RESPONSE'),
    );
})->with([
    'bare array' => [[]],
    'missing data' => [['current_page' => 1, 'per_page' => 25, 'total' => 0]],
    'missing current page' => [['data' => [], 'per_page' => 25, 'total' => 0]],
    'missing per page' => [['data' => [], 'current_page' => 1, 'total' => 0]],
    'missing total' => [['data' => [], 'current_page' => 1, 'per_page' => 25]],
    'data is an object' => [array_replace(log1DeliveryPage(), ['data' => new stdClass])],
    'nonpositive current page' => [array_replace(log1DeliveryPage(), ['current_page' => 0])],
    'current page is a string' => [array_replace(log1DeliveryPage(), ['current_page' => '1'])],
    'current page differs from requested page' => [log1DeliveryPage(page: 2)],
    'nonpositive page size' => [array_replace(log1DeliveryPage(), ['per_page' => 0])],
    'page size above provider limit' => [log1DeliveryPage(perPage: 101)],
    'page size differs from requested size' => [log1DeliveryPage(perPage: 10)],
    'page size is a string' => [array_replace(log1DeliveryPage(), ['per_page' => '25'])],
    'negative total' => [array_replace(log1DeliveryPage(), ['total' => -1])],
    'total is a string' => [array_replace(log1DeliveryPage(), ['total' => '0'])],
    'more records than page size' => [log1DeliveryPage(array_fill(0, 26, log1DeliveryPayload()))],
    'more records than total' => [log1DeliveryPage([log1DeliveryPayload()], total: 0)],
    'last page inconsistent with total' => [array_replace(log1DeliveryPage(total: 30), ['last_page' => 1])],
    'last page is a string' => [array_replace(log1DeliveryPage(), ['last_page' => '1'])],
    'non-null range on empty page' => [array_replace(log1DeliveryPage(), ['from' => 1, 'to' => 1])],
    'incorrect range on nonempty page' => [array_replace(log1DeliveryPage([log1DeliveryPayload()]), ['from' => 2])],
    'invalid record ID' => [log1DeliveryPage([log1DeliveryPayload(['delivery_id' => 123])])],
]);

it('rejects invalid numeric pagination parameters and URL selectors before sending a request', function (mixed $page, mixed $perPage) {
    Http::fake();

    expect(fn () => app(Log1DeliveryClient::class)->listDeliveries($page, $perPage))
        ->toThrow(InvalidArgumentException::class, 'LOG 1 pagination requires a positive integer page and a page size from 1 to 100.');
    Http::assertNothingSent();
})->with([
    'page zero' => [0, 25],
    'negative page' => [-1, 25],
    'string page' => ['2', 25],
    'fractional page' => [1.5, 25],
    'page size zero' => [1, 0],
    'page size above maximum' => [1, 101],
    'string page size' => [1, '25'],
    'absolute URL on another host' => ['https://untrusted.test/page', 25],
    'absolute URL on the configured host' => ['https://log1.test/api/v1/integrations/fleet/deliveries?page=2', 25],
    'relative URL' => ['/fleet/deliveries?page=2', 25],
    'query only' => ['?page=2', 25],
]);

it('scans short pages in order using trusted requests and stops at the reported last page', function () {
    $deliveries = [
        log1DeliveryPayload(),
        log1DeliveryPayload(['delivery_id' => '001']),
        log1DeliveryPayload(['delivery_id' => '1']),
    ];
    Http::fake([
        log1DeliveryListUrl(1, 2) => Http::response(log1DeliveryPage([$deliveries[0]], 1, 2, 5) + [
            'next_page_url' => 'https://untrusted.test/next',
        ]),
        log1DeliveryListUrl(2, 2) => Http::response(log1DeliveryPage([$deliveries[1]], 2, 2, 5) + [
            'next_page_url' => 'https://untrusted.test/next-again',
        ]),
        log1DeliveryListUrl(3, 2) => Http::response(log1DeliveryPage([$deliveries[2]], 3, 2, 5) + [
            'next_page_url' => 'https://untrusted.test/beyond-last',
        ]),
    ]);

    $result = app(Log1DeliveryClient::class)->listAllDeliveries(perPage: 2, maxPages: 3);
    expect(array_column($result, 'delivery_id'))->toBe(['MR-20261120-0001', '001', '1']);
    expect(Http::recorded()->map(fn (array $exchange): string => $exchange[0]->url())->all())->toBe([
        log1DeliveryListUrl(1, 2), log1DeliveryListUrl(2, 2), log1DeliveryListUrl(3, 2),
    ]);
    Http::assertSentCount(3);
});

it('finishes scanning an empty list after a single page', function () {
    Http::fake([log1DeliveryListUrl() => Http::response(log1DeliveryPage())]);

    expect(app(Log1DeliveryClient::class)->listAllDeliveries())->toBe([]);
    Http::assertSentCount(1);
});

it('detects duplicate IDs within a page', function () {
    $delivery = log1DeliveryPayload();
    Http::fake([log1DeliveryListUrl() => Http::response(log1DeliveryPage([$delivery, $delivery]))]);

    expect(fn () => app(Log1DeliveryClient::class)->listDeliveries())->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_DUPLICATE_ID')
            ->and($exception->getMessage())->not->toContain($delivery['delivery_id']),
    );
});

it('stops at the first duplicate ID across pages', function () {
    $delivery = log1DeliveryPayload();
    Http::fake([
        log1DeliveryListUrl(1, 1) => Http::response(log1DeliveryPage([$delivery], 1, 1, 3)),
        log1DeliveryListUrl(2, 1) => Http::response(log1DeliveryPage([$delivery], 2, 1, 3)),
    ]);

    expect(fn () => app(Log1DeliveryClient::class)->listAllDeliveries(perPage: 1))->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_DUPLICATE_ID'),
    );
    Http::assertSentCount(2);
});

it('aborts a scan on repeated page metadata or a changing total', function (int $reportedPage, int $reportedTotal, string $errorCode) {
    Http::fake([
        log1DeliveryListUrl(1, 2) => Http::response(log1DeliveryPage([log1DeliveryPayload()], 1, 2, 5)),
        log1DeliveryListUrl(2, 2) => Http::response(log1DeliveryPage(
            [log1DeliveryPayload(['delivery_id' => 'MR-aBc-0002'])],
            $reportedPage,
            2,
            $reportedTotal,
        )),
    ]);

    expect(fn () => app(Log1DeliveryClient::class)->listAllDeliveries(perPage: 2))->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe($errorCode),
    );
    Http::assertSentCount(2);
})->with([
    'repeated page' => [1, 5, 'DELIVERY_API_INVALID_RESPONSE'],
    'total changed' => [2, 6, 'DELIVERY_API_PAGINATION_CHANGED'],
]);

it('rejects an over-limit scan without fetching more pages', function (int $maxPages, int $total) {
    Http::fake([log1DeliveryListUrl() => Http::response(log1DeliveryPage([log1DeliveryPayload()], total: $total))]);

    expect(fn () => app(Log1DeliveryClient::class)->listAllDeliveries(maxPages: $maxPages))->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_PAGE_LIMIT_EXCEEDED'),
    );
    Http::assertSentCount(1);
})->with([
    'caller bound' => [2, 51],
    'hard ceiling' => [10, 251],
]);

it('rejects invalid scan limits before any request', function (mixed $limit) {
    Http::fake();

    expect(fn () => app(Log1DeliveryClient::class)->listAllDeliveries(maxPages: $limit))
        ->toThrow(InvalidArgumentException::class, 'The LOG 1 delivery scan must be limited to between 1 and 10 pages.');
    Http::assertNothingSent();
})->with([0, 11, '2']);

it('normalizes the sample delivery and reports its unresolved destination', function () {
    $delivery = log1DeliveryPayload();
    $url = 'https://log1.test/api/v1/integrations/fleet/deliveries/'.$delivery['delivery_id'];
    Http::fake([$url => Http::response(['data' => $delivery + ['internal_metadata' => 'discard this field']])]);

    expect(app(Log1DeliveryClient::class)->getDelivery($delivery['delivery_id']))
        ->toBe($delivery + ['scheduling_blockers' => ['fleet_eligibility_unconfirmed', 'destination_unresolved']]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'GET'
        && $request->hasHeader('X-API-Key', 'synthetic-delivery-api-key'));
});

it('rejects missing or invalid detail wrappers', function (array $response) {
    Http::fake(['*fleet/deliveries/MR-20261120-0001' => Http::response($response)]);

    expect(fn () => app(Log1DeliveryClient::class)->getDelivery('MR-20261120-0001'))->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_INVALID_RESPONSE'),
    );
})->with([
    'bare delivery' => [log1DeliveryPayload()],
    'null data' => [['data' => null]],
    'array data' => [['data' => [log1DeliveryPayload()]]],
]);

it('preserves opaque string IDs and multiple items without assigning transport eligibility', function () {
    $delivery = log1DeliveryPayload([
        'delivery_id' => 'mr-AbC_0001.2~A',
        'destination' => ['department' => 'Emergency', 'location' => 'Loading gate', 'address' => '20 Sample Road'],
        'items' => [
            ['sku' => 'SUP-001', 'name' => 'Item one', 'quantity' => 12, 'unit' => 'piece', 'pickup_location' => 'Main Warehouse'],
            ['sku' => 'SUP-002', 'name' => 'Item two', 'quantity' => 2.5, 'unit' => 'meter', 'pickup_location' => 'Annex Warehouse'],
        ],
    ]);
    Http::fake(['*fleet/deliveries/mr-AbC_0001.2~A' => Http::response(['data' => $delivery])]);

    $result = app(Log1DeliveryClient::class)->getDelivery($delivery['delivery_id']);

    expect($result['delivery_id'])->toBe('mr-AbC_0001.2~A')
        ->and($result['items'])->toBe($delivery['items'])
        ->and($result['scheduling_blockers'])->toBe(['fleet_eligibility_unconfirmed'])
        ->and($result)->not->toHaveKeys(['eligible_for_fleet', 'vehicle_capacity']);
});

it('treats absent or partial destination details as a blocker', function (?array $destination) {
    $delivery = log1DeliveryPayload(['destination' => $destination]);
    if ($destination === null) {
        unset($delivery['destination']);
    }
    Http::fake(['*fleet/deliveries/MR-20261120-0001' => Http::response(['data' => $delivery])]);

    $result = app(Log1DeliveryClient::class)->getDelivery($delivery['delivery_id']);

    expect($result['scheduling_blockers'])->toBe(['fleet_eligibility_unconfirmed', 'destination_unresolved']);
})->with([
    'omitted destination' => [null],
    'blank location with address' => [['location' => ' ', 'address' => '20 Sample Road']],
    'receiving point without address' => [['location' => 'Receiving gate', 'address' => null]],
]);

it('looks up a delivery after it leaves the list and preserves the explicit acknowledgment statuses', function () {
    $delivery = log1DeliveryPayload([
        'status' => 'department_acknowledged',
        'supply_status' => 'acknowledged',
        'acknowledged_at' => '2026-11-25T09:45:00+08:00',
    ]);
    Http::fake([
        log1DeliveryListUrl() => Http::sequence()
            ->push(log1DeliveryPage([log1DeliveryPayload()]))
            ->push(log1DeliveryPage()),
        '*fleet/deliveries/MR-20261120-0001' => Http::response(['data' => $delivery]),
    ]);

    $client = app(Log1DeliveryClient::class);
    expect($client->listDeliveries()['data'][0]['delivery_id'])->toBe($delivery['delivery_id'])
        ->and($client->listDeliveries()['data'])->toBe([])
        ->and($client->getDelivery($delivery['delivery_id']))->toBe($delivery + [
            'scheduling_blockers' => ['fleet_eligibility_unconfirmed', 'destination_unresolved', 'delivery_acknowledged'],
        ]);
    Http::assertSentCount(3);
});

it('keeps partial issuance blocked in list and detail responses', function (string $status, string $supplyStatus) {
    $delivery = log1DeliveryPayload([
        'status' => $status,
        'supply_status' => $supplyStatus,
        'delivery_method' => 'fleet',
        'destination' => ['department' => 'Emergency', 'location' => 'Loading gate', 'address' => '20 Sample Road'],
    ]);
    Http::fake([
        log1DeliveryListUrl() => Http::response(log1DeliveryPage([$delivery])),
        '*fleet/deliveries/MR-20261120-0001' => Http::response(['data' => $delivery]),
    ]);

    $client = app(Log1DeliveryClient::class);
    $detail = $client->getDelivery($delivery['delivery_id']);
    expect($detail['status'])->toBe($status)
        ->and($detail['supply_status'])->toBe($supplyStatus)
        ->and($detail['scheduling_blockers'])->toBe(['delivery_not_fully_issued'])
        ->and($client->listDeliveries()['data'])->toBe([$detail]);
})->with([
    ['picking', 'issued'],
    ['ready_for_scheduling', 'picking'],
]);

it('rejects missing required delivery fields', function (string $field) {
    $delivery = log1DeliveryPayload();
    unset($delivery[$field]);
    Http::fake(['*fleet/deliveries/MR-20261120-0001' => Http::response(['data' => $delivery])]);

    expect(fn () => app(Log1DeliveryClient::class)->getDelivery('MR-20261120-0001'))->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_INVALID_RESPONSE'),
    );
})->with(['delivery_id', 'status', 'supply_status', 'department', 'urgency', 'required_date', 'issued_at', 'items']);

it('rejects mismatched IDs and malformed delivery field values', function (array $overrides) {
    Http::fake(['*fleet/deliveries/MR-20261120-0001' => Http::response(['data' => log1DeliveryPayload($overrides)])]);

    expect(fn () => app(Log1DeliveryClient::class)->getDelivery('MR-20261120-0001'))->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_INVALID_RESPONSE'),
    );
})->with([
    'different ID' => [['delivery_id' => 'mr-20261120-0001']],
    'numeric ID' => [['delivery_id' => 202611200001]],
    'invalid calendar date' => [['required_date' => '2026-02-30']],
    'missing timestamp offset' => [['issued_at' => '2026-11-20T02:30:00']],
    'invalid acknowledgment time' => [['acknowledged_at' => '2026-11-25T09:99:00Z']],
    'invalid delivery method type' => [['delivery_method' => true]],
    'invalid contact' => [['pickup_contact' => ['phone' => 90234]]],
    'invalid destination' => [['destination' => 'Emergency']],
    'invalid item quantity' => [['items' => [['sku' => 'SUP-001', 'name' => 'Item', 'quantity' => -1, 'unit' => 'piece']]]],
]);

it('preserves Fleet designation, receiving details and time-only windows in both list and detail', function (?array $window) {
    $delivery = log1DeliveryPayload([
        'delivery_method' => 'fleet',
        'destination' => [
            'department' => 'Emergency',
            'location' => 'Synthetic Receiving Point',
            'address' => 'Synthetic Hospital',
            'contact' => ['name' => 'Synthetic Receiver', 'phone' => null, 'role' => 'delivery_recipient'],
        ],
        'delivery_time_window' => $window,
    ]);
    Http::fake([
        log1DeliveryListUrl() => Http::response(log1DeliveryPage([$delivery])),
        '*fleet/deliveries/MR-20261120-0001' => Http::response(['data' => $delivery]),
    ]);

    $client = app(Log1DeliveryClient::class);
    $expected = $delivery + ['scheduling_blockers' => []];

    expect($client->listDeliveries())->toBe(log1DeliveryPage([$expected]))
        ->and($client->getDelivery($delivery['delivery_id']))->toBe($expected);
    Http::assertSentCount(2);
})->with([
    'normal window' => [['start' => '08:00', 'end' => '10:00', 'timezone' => 'Asia/Manila']],
    'overnight window' => [['start' => '23:00', 'end' => '01:00', 'timezone' => 'Asia/Manila']],
    'null window' => [null],
]);

it('keeps old and non-Fleet records visible with their own blockers', function (?string $method, ?string $expectedMethod, string $blocker) {
    $delivery = log1DeliveryPayload([
        'delivery_method' => $method,
        'destination' => ['location' => 'Receiving gate', 'address' => '20 Sample Road'],
    ]);
    if ($method === null) {
        unset($delivery['delivery_method']);
    }
    Http::fake([log1DeliveryListUrl() => Http::response(log1DeliveryPage([$delivery]))]);

    $result = app(Log1DeliveryClient::class)->listDeliveries();

    expect($result['total'])->toBe(1)
        ->and($result['data'][0]['delivery_method'])->toBe($expectedMethod)
        ->and($result['data'][0]['scheduling_blockers'])->toBe([$blocker]);
})->with([
    'old fixture without a method' => [null, null, 'fleet_eligibility_unconfirmed'],
    'blank method' => [' ', null, 'fleet_eligibility_unconfirmed'],
    'other method' => ['pickup', 'pickup', 'delivery_not_designated_for_fleet'],
    'different casing' => ['Fleet', 'Fleet', 'delivery_not_designated_for_fleet'],
    'padded value' => [' fleet ', ' fleet ', 'delivery_not_designated_for_fleet'],
]);

it('rejects malformed non-null delivery time windows', function (mixed $window) {
    Http::fake(['*fleet/deliveries/MR-20261120-0001' => Http::response(['data' => log1DeliveryPayload([
        'delivery_time_window' => $window,
    ])])]);

    expect(fn () => app(Log1DeliveryClient::class)->getDelivery('MR-20261120-0001'))->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('DELIVERY_API_INVALID_RESPONSE'),
    );
})->with([
    'string' => ['08:00–10:00'],
    'list' => [['08:00', '10:00', 'Asia/Manila']],
    'missing end' => [['start' => '08:00', 'timezone' => 'Asia/Manila']],
    'nonpadded hour' => [['start' => '8:00', 'end' => '10:00', 'timezone' => 'Asia/Manila']],
    'full timestamp' => [['start' => '2026-11-25T09:00:00+08:00', 'end' => '10:00', 'timezone' => 'Asia/Manila']],
    'out-of-range hour' => [['start' => '08:00', 'end' => '24:00', 'timezone' => 'Asia/Manila']],
    'out-of-range minute' => [['start' => '08:60', 'end' => '10:00', 'timezone' => 'Asia/Manila']],
    'unknown timezone' => [['start' => '08:00', 'end' => '10:00', 'timezone' => 'Asia/Invalid']],
    'numeric timezone' => [['start' => '08:00', 'end' => '10:00', 'timezone' => 8]],
]);

it('rejects malformed or non-JSON responses', function (string $body, string $contentType) {
    Http::fake(['*fleet/deliveries*' => Http::response($body, 200, ['Content-Type' => $contentType])]);

    $client = app(Log1DeliveryClient::class);
    $check = fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('LOG1_API_INVALID_RESPONSE');
    expect(fn () => $client->listDeliveries())->toThrow($check)
        ->and(fn () => $client->getDelivery('MR-20261120-0001'))->toThrow($check);
})->with([
    ['{malformed', 'application/json'],
    ['"scalar"', 'application/json'],
    ['[]', 'text/html'],
]);

it('maps HTTP failures without exposing credentials or following redirects', function (int $status, string $code) {
    Log::spy();
    Http::fake(['*fleet/deliveries*' => Http::response([
        'message' => 'Provider echoed synthetic-delivery-api-key and Synthetic Requisition Contact',
    ], $status, ['Location' => 'https://untrusted.test/redirect'])]);

    $client = app(Log1DeliveryClient::class);
    $check = fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe($code)
        ->and($exception->getMessage())->not->toContain('synthetic-delivery-api-key')
        ->and($exception->getMessage())->not->toContain('Synthetic Requisition Contact')
        ->and($exception->getPrevious())->toBeNull();
    expect(fn () => $client->listDeliveries())->toThrow($check)
        ->and(fn () => $client->getDelivery('MR-20261120-0001'))->toThrow($check);
    Http::assertSentCount(2);
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');
})->with([
    'invalid API key' => [401, 'LOG1_API_AUTHENTICATION_FAILED'],
    'forbidden' => [403, 'LOG1_API_FORBIDDEN'],
    'missing delivery' => [404, 'LOG1_API_NOT_FOUND'],
    'rate limited' => [429, 'LOG1_API_RATE_LIMITED'],
    'redirect rejected' => [302, 'LOG1_API_UNAVAILABLE'],
]);

it('limits timeout retries and suppresses transport diagnostics', function () {
    $sequence = Http::fakeSequence(log1DeliveryListUrl())
        ->pushFailedConnection('Synthetic timeout with synthetic-delivery-api-key')
        ->pushFailedConnection('Synthetic timeout with synthetic-delivery-api-key');

    expect(fn () => app(Log1DeliveryClient::class)->listDeliveries())->toThrow(
        fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe('LOG1_API_CONNECTION_FAILED')
            ->and($exception->getMessage())->not->toContain('synthetic-delivery-api-key')
            ->and($exception->getPrevious())->toBeNull(),
    );
    expect($sequence->isEmpty())->toBeTrue();
});

it('sends no requests with the integration disabled or an insecure provider URL', function (array $settings, string $code) {
    config($settings);
    Http::fake();

    $client = app(Log1DeliveryClient::class);
    $check = fn (Log1ApiException $exception) => expect($exception->errorCode)->toBe($code);
    expect(fn () => $client->listDeliveries())->toThrow($check)
        ->and(fn () => $client->listAllDeliveries())->toThrow($check)
        ->and(fn () => $client->getDelivery('MR-20261120-0001'))->toThrow($check);
    Http::assertNothingSent();
})->with([
    'disabled' => [['services.log1.enabled' => false], 'INTEGRATION_DISABLED'],
    'insecure URL' => [['services.log1.outbound.base_url' => 'http://log1.test/api/v1/integrations'], 'LOG1_API_NOT_CONFIGURED'],
]);

it('rejects invalid delivery IDs before sending a request', function (mixed $id) {
    Http::fake();

    expect(fn () => app(Log1DeliveryClient::class)->getDelivery($id))
        ->toThrow(InvalidArgumentException::class, 'Invalid LOG 1 delivery ID.');
    Http::assertNothingSent();
})->with([
    'empty' => [''],
    'numeric input' => [42],
    'single dot' => ['.'],
    'double dot' => ['..'],
    'path separator' => ['part/other'],
    'backslash' => ['part\\other'],
    'percent encoding' => ['part%20other'],
    'query delimiter' => ['part?other'],
    'fragment delimiter' => ['part#other'],
    'control characters' => ["part\r\nother"],
    'overlong' => [str_repeat('a', 256)],
]);

it('requires a provider-relative endpoint path in the shared transport', function () {
    Http::fake();

    expect(fn () => app(Log1HttpClient::class)->getJson('fleet/deliveries'))
        ->toThrow(InvalidArgumentException::class, 'Invalid LOG 1 endpoint path.');
    Http::assertNothingSent();
});
