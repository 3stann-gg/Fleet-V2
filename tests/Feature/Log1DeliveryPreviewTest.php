<?php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const LOG1_PREVIEW_LIST_URL = 'https://log1.test/api/v1/integrations/fleet/deliveries';
const LOG1_PREVIEW_TEST_KEY = 'synthetic-log1-preview-test-key';

function log1PreviewDelivery(array $overrides = []): array
{
    return array_replace([
        'delivery_id' => 'MR-test-0001',
        'status' => 'ready_for_scheduling',
        'supply_status' => 'issued',
        'department' => 'Emergency',
        'urgency' => 'urgent',
        'required_date' => '2026-11-25',
        'issued_at' => '2026-11-20T02:30:00.000000Z',
        'acknowledged_at' => null,
        'pickup_contact' => null,
        'destination' => [
            'department' => 'Emergency',
            'location' => 'Receiving Bay B',
            'address' => '1 Example Hospital Road',
            'contact' => [
                'name' => 'Synthetic Receiving Contact',
                'phone' => '09990000000',
                'role' => 'requisition_requester',
            ],
        ],
        'delivery_time_window' => null,
        'items' => [[
            'sku' => 'SUP-001',
            'name' => 'Sterile gauze',
            'quantity' => 12,
            'unit' => 'piece',
            'pickup_location' => 'Central Warehouse',
        ]],
    ], $overrides);
}

function fakeLog1PreviewPage(array $deliveries = [], int $page = 1, int $perPage = 25, ?int $total = null): string
{
    $total ??= count($deliveries);
    $offset = ($page - 1) * $perPage;
    $url = LOG1_PREVIEW_LIST_URL.'?per_page='.$perPage.'&page='.$page;

    Http::fake([$url => Http::response([
        'data' => $deliveries,
        'current_page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'last_page' => max(1, (int) ceil($total / $perPage)),
        'from' => $deliveries === [] ? null : $offset + 1,
        'to' => $deliveries === [] ? null : $offset + count($deliveries),
        'next_page_url' => 'https://untrusted.test/next',
        'links' => [['url' => 'https://untrusted.test/link']],
    ])]);

    return $url;
}

beforeEach(function () {
    config([
        'services.log1.enabled' => true,
        'services.log1.outbound.base_url' => 'https://log1.test/api/v1/integrations/',
        'services.log1.outbound.key' => LOG1_PREVIEW_TEST_KEY,
    ]);
    Http::preventStrayRequests();
});

it('lets authorized Fleet staff open the preview from reservations and reads one page', function (string $role) {
    $url = fakeLog1PreviewPage([log1PreviewDelivery()]);
    $this->actingAs(User::factory()->create(['role' => $role]));

    $this->get(route('reservation.index'))
        ->assertOk()
        ->assertSee('LOG 1 Delivery Preview');
    Http::assertNothingSent();

    $this->get(route('reservation.log1-deliveries.index'))
        ->assertOk()
        ->assertSee('MR-test-0001')
        ->assertSee('Emergency')
        ->assertSee('Ready For Scheduling')
        ->assertSee('Issued')
        ->assertSee('Urgent')
        ->assertSee('2026-11-25')
        ->assertSee('2026-11-20 02:30 +00:00')
        ->assertSee('Central Warehouse')
        ->assertSee('Receiving Bay B')
        ->assertSee('1 Example Hospital Road')
        ->assertSee('Sterile gauze · 12 piece')
        ->assertSee('Fleet eligibility is unconfirmed.')
        ->assertSee('data-log1-loading', escape: false)
        ->assertDontSee('Synthetic Receiving Contact')
        ->assertDontSee(LOG1_PREVIEW_TEST_KEY)
        ->assertDontSee('X-API-Key');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'GET'
        && $request->hasHeader('X-API-Key', LOG1_PREVIEW_TEST_KEY));
})->with(['fleet_manager', 'dispatcher']);

it('renders a keyboard-accessible detail link for each delivery and loads the exact selected ID', function () {
    $deliveries = [
        log1PreviewDelivery([
            'delivery_id' => 'MR-Link-aB-0001',
            'pickup_contact' => ['name' => 'Synthetic Warehouse Contact', 'phone' => null, 'role' => 'warehouse_staff'],
        ]),
        log1PreviewDelivery(['delivery_id' => 'MR-Link-0002', 'department' => 'Radiology']),
        log1PreviewDelivery(['delivery_id' => '0003', 'department' => 'Pharmacy']),
    ];
    fakeLog1PreviewPage($deliveries);
    foreach ($deliveries as $delivery) {
        Http::fake([LOG1_PREVIEW_LIST_URL.'/'.$delivery['delivery_id'] => Http::response(['data' => $delivery])]);
    }

    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $list = $this->get(route('reservation.log1-deliveries.index'))->assertOk();
    $document = new DOMDocument;
    $document->loadHTML($list->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $links = (new DOMXPath($document))->query('//table[@aria-label="Issued LOG 1 deliveries"]/tbody/tr/td/a[normalize-space(.)="View Details"]');

    expect($links->length)->toBe(count($deliveries));
    Http::assertSentCount(1);

    foreach ($links as $index => $link) {
        $delivery = $deliveries[$index];
        $id = $delivery['delivery_id'];
        $href = $link->getAttribute('href');
        expect($href)->toBe(route('reservation.log1-deliveries.show', $id, absolute: false))
            ->and($link->getAttribute('aria-label'))->toBe('View Details for '.$id)
            ->and($link->hasAttribute('tabindex'))->toBeFalse();

        $detail = $this->get($href)
            ->assertOk()
            ->assertSeeInOrder(['Back to Deliveries', $id, $delivery['department']])
            ->assertSee('href="'.route('reservation.log1-deliveries.index', absolute: false).'"', escape: false)
            ->assertSee('Acknowledged at')
            ->assertSee('Not recorded')
            ->assertSee('Delivery time window')
            ->assertSee('Synthetic Receiving Contact')
            ->assertSee('SUP-001')
            ->assertSee('12 piece')
            ->assertDontSee(LOG1_PREVIEW_TEST_KEY);

        if ($delivery['pickup_contact'] !== null) {
            $detail->assertSee($delivery['pickup_contact']['name']);
        }

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === LOG1_PREVIEW_LIST_URL.'/'.$id);
    }

    Http::assertSentCount(1 + count($deliveries));
});

it('uses session authentication on both preview routes', function () {
    $this->get(route('reservation.log1-deliveries.index'))->assertRedirectToRoute('login');
    $this->get(route('reservation.log1-deliveries.show', 'MR-test-0001'))->assertRedirectToRoute('login');
    Http::assertNothingSent();
});

it('hides the link and denies direct access to roles without the preview permission', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));

    $this->get(route('reservation.index'))
        ->assertOk()
        ->assertDontSee('LOG 1 Delivery Preview');
    $this->get(route('reservation.log1-deliveries.index'))->assertForbidden();
    $this->get(route('reservation.log1-deliveries.show', 'MR-test-0001'))->assertForbidden();
    Http::assertNothingSent();
})->with(['department_head', 'driver', 'it_admin']);

it('rejects invalid delivery IDs before making a LOG 1 request', function (string $id) {
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.log1-deliveries.show', $id))
        ->assertNotFound()
        ->assertSee('The requested LOG 1 delivery could not be found.')
        ->assertSee('Back to Deliveries');

    Http::assertNothingSent();
})->with(['invalid!', 'https:untrusted.test']);

it('makes no calls and shows no records while the integration is disabled', function () {
    config(['services.log1.enabled' => false]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));

    $this->get(route('reservation.index'))->assertOk()->assertDontSee('LOG 1 Delivery Preview');
    $this->get(route('reservation.log1-deliveries.index'))
        ->assertStatus(503)
        ->assertSee('The LOG 1 delivery preview is disabled.');
    $this->get(route('reservation.log1-deliveries.show', 'MR-test-0001'))
        ->assertStatus(503)
        ->assertSee('The LOG 1 delivery preview is disabled.')
        ->assertDontSee('MR-test-0001');
    Http::assertNothingSent();
});

it('renders local pagination links and applies the chosen page size without prefetching', function () {
    $url = fakeLog1PreviewPage([log1PreviewDelivery()], page: 2, perPage: 10, total: 32);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.log1-deliveries.index', ['page' => 2, 'per_page' => 10]))
        ->assertOk()
        ->assertSee('Page 2 of 4')
        ->assertSee(route('reservation.log1-deliveries.index', ['per_page' => 10, 'page' => 3], absolute: false))
        ->assertDontSee('untrusted.test');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url);
});

it('rejects invalid pagination before calling LOG 1', function (array $params) {
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.log1-deliveries.index', $params))
        ->assertUnprocessable()
        ->assertSee('Enter a positive page number and a page size from 1 to 100.');
    Http::assertNothingSent();
})->with([
    'too many per page' => [['per_page' => 101]],
    'nonpositive page' => [['page' => 0]],
    'array page size' => [['per_page' => [25]]],
    'page URL' => [['page' => 'https://untrusted.test/page']],
]);

it('shows an empty list without exposing provider pagination links', function () {
    fakeLog1PreviewPage();

    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.log1-deliveries.index'))
        ->assertOk()
        ->assertSee('No issued deliveries are awaiting acknowledgment.')
        ->assertDontSee('untrusted.test');
    Http::assertSentCount(1);
});

it('reads an acknowledged delivery by its exact ID and highlights scheduling blockers', function () {
    $deliveryId = 'MR-aB-0001';
    $url = LOG1_PREVIEW_LIST_URL.'/'.$deliveryId;
    Http::fake([$url => Http::response(['data' => log1PreviewDelivery([
        'delivery_id' => $deliveryId,
        'status' => 'department_acknowledged',
        'supply_status' => 'acknowledged',
        'acknowledged_at' => '2026-11-21T10:00:00Z',
        'destination' => null,
    ])])]);

    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.log1-deliveries.show', $deliveryId))
        ->assertOk()
        ->assertSee($deliveryId)
        ->assertSee('Department Acknowledged')
        ->assertSee('Acknowledged at')
        ->assertSee('Destination information is missing.')
        ->assertSee('The department has already acknowledged this delivery.')
        ->assertSee('This delivery is not ready for scheduling.')
        ->assertSee('Fleet eligibility is unconfirmed.')
        ->assertSee('Delivery time window')
        ->assertSee('Not provided')
        ->assertSee('Sterile gauze')
        ->assertSee('Central Warehouse')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Pragma', 'no-cache');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url);
});

it('escapes provider text on both screens and keeps contact data out of logs', function () {
    Log::spy();
    $externalText = '<script>alert("synthetic provider text")</script>';
    $delivery = log1PreviewDelivery(['department' => $externalText]);
    $delivery['destination']['contact']['name'] = '<b>Synthetic Contact</b>';
    fakeLog1PreviewPage([$delivery]);
    Http::fake([LOG1_PREVIEW_LIST_URL.'/'.$delivery['delivery_id'] => Http::response(['data' => $delivery])]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));

    $this->get(route('reservation.log1-deliveries.index'))
        ->assertOk()
        ->assertSee($externalText)
        ->assertDontSee($externalText, escape: false)
        ->assertDontSee('09990000000')
        ->assertDontSee(LOG1_PREVIEW_TEST_KEY);
    $this->get(route('reservation.log1-deliveries.show', $delivery['delivery_id']))
        ->assertOk()
        ->assertSee($externalText)
        ->assertDontSee($externalText, escape: false)
        ->assertSee('<b>Synthetic Contact</b>')
        ->assertDontSee('<b>Synthetic Contact</b>', escape: false)
        ->assertSee('09990000000')
        ->assertDontSee(LOG1_PREVIEW_TEST_KEY);

    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('shows a safe error for provider failures and malformed responses', function (string $failure, string $message) {
    $url = LOG1_PREVIEW_LIST_URL.'/MR-test-0001';
    $delivery = log1PreviewDelivery();
    $response = match ($failure) {
        'authentication' => Http::response(['error' => LOG1_PREVIEW_TEST_KEY.' Synthetic Contact'], 401),
        'malformed' => Http::response('{'),
        'malformed window' => Http::response(['data' => array_replace($delivery, ['delivery_time_window' => ['start' => 'synthetic']])]),
    };
    Http::fake([$url => $response]);

    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.log1-deliveries.show', 'MR-test-0001'))
        ->assertStatus(502)
        ->assertSee($message)
        ->assertDontSee('Synthetic Contact')
        ->assertDontSee(LOG1_PREVIEW_TEST_KEY);
    Http::assertSentCount(1);
})->with([
    'authentication' => ['authentication', 'LOG 1 deliveries are temporarily unavailable.'],
    'malformed response' => ['malformed', 'LOG 1 returned incomplete or invalid delivery information.'],
    'malformed time window' => ['malformed window', 'LOG 1 returned incomplete or invalid delivery information.'],
]);

it('renders the updated Fleet contract without creating reservations or dispatches', function () {
    $delivery = log1PreviewDelivery([
        'delivery_method' => 'fleet',
        'delivery_time_window' => ['start' => '08:00', 'end' => '10:00', 'timezone' => 'Asia/Manila'],
    ]);
    $delivery['destination']['contact']['phone'] = null;
    $nonFleetDelivery = log1PreviewDelivery(['delivery_id' => 'MR-test-pickup', 'delivery_method' => 'pickup']);
    fakeLog1PreviewPage([$delivery, $nonFleetDelivery]);
    Http::fake([LOG1_PREVIEW_LIST_URL.'/'.$delivery['delivery_id'] => Http::response(['data' => $delivery])]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));

    $this->get(route('reservation.log1-deliveries.index'))
        ->assertOk()
        ->assertSee('Delivery method: fleet')
        ->assertSee('Delivery method: pickup')
        ->assertSee('LOG 1 has not designated this delivery for Fleet transportation.')
        ->assertSee('1 Example Hospital Road')
        ->assertDontSee('Synthetic Receiving Contact')
        ->assertDontSee(LOG1_PREVIEW_TEST_KEY);
    $this->get(route('reservation.log1-deliveries.show', $delivery['delivery_id']))
        ->assertOk()
        ->assertSeeInOrder(['Delivery method', 'fleet', 'Receiving point', 'Receiving Bay B', '1 Example Hospital Road'])
        ->assertSee('08:00–10:00')
        ->assertSee('(Asia/Manila)')
        ->assertSee('Receiving contact')
        ->assertSee('Synthetic Receiving Contact')
        ->assertSee('No scheduling blockers reported.')
        ->assertDontSee('Fleet eligibility is unconfirmed.')
        ->assertDontSee('Destination information is missing.')
        ->assertDontSee(LOG1_PREVIEW_TEST_KEY);
    $this->post(route('reservation.log1-deliveries.index'))->assertStatus(405);
    $this->post(route('reservation.log1-deliveries.show', $delivery['delivery_id']))->assertStatus(405);

    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('dispatch', 0);
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});
