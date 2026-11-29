<?php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function fakeSupplierPickupPreview(int $page = 1, int $perPage = 25, bool $empty = false): void
{
    $pickup = [
        'delivery_id' => 'ASN-preview-001',
        'delivery_type' => 'supplier_pickup',
        'asn_number' => 'ASN-preview-001',
        'purchase_order_number' => 'PO-preview-001',
        'status' => 'ready_for_pickup',
        'expected_arrival_date' => '2026-12-31',
        'supplier' => [
            'name' => '<script>Synthetic supplier</script>',
            'pickup_address' => '1 Synthetic Road',
            'pickup_location' => 'Warehouse Bay 2',
            'contact_name' => '<b>Synthetic contact</b>',
            'contact_phone' => '000000555',
        ],
        'destination' => ['facility' => 'Receiving Dock A'],
        'is_cold_chain' => true,
        'status_callback' => ['path' => 'https://untrusted.test/callback'],
        'items' => [['sku' => 'SYN-001', 'name' => 'Synthetic supplies', 'quantity' => 18, 'unit' => 'Box']],
    ];
    $total = $empty ? 0 : ($page - 1) * $perPage + 1;

    Http::fake(['https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups?per_page='.$perPage.'&page='.$page => Http::response([
        'data' => $empty ? [] : [$pickup],
        'current_page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'last_page' => max(1, $page),
        'from' => $empty ? null : $total,
        'to' => $empty ? null : $total,
        'next_page_url' => 'https://untrusted.test/page',
    ])]);
}

beforeEach(function () {
    config([
        'services.log2.supplier_pickups.enabled' => true,
        'services.log1.enabled' => false,
        'services.log1.outbound.base_url' => 'https://supply.djnrmhs.com/api/v1/integrations',
        'services.log1.outbound.key' => 'synthetic-supplier-preview-key',
    ]);
    Http::preventStrayRequests();
});

it('renders the read-only preview for authorized roles and protects contact details and the key', function (string $role, bool $contactsVisible) {
    fakeSupplierPickupPreview();
    Log::spy();
    $this->actingAs(User::factory()->create(['role' => $role]));
    $this->get(route('reservation.index'))->assertOk()
        ->assertSee('Supplier Pickup Preview')
        ->assertDontSee('LOG 1 Delivery Preview');
    Http::assertNothingSent();

    $response = $this->get(route('reservation.supplier-pickups.index'))->assertOk()
        ->assertSee('ASN-preview-001')
        ->assertSee('View Details')
        ->assertSee(route('reservation.supplier-pickups.show', 'ASN-preview-001', absolute: false))
        ->assertSee('Automatic polling disabled')
        ->assertSee('PO-preview-001')
        ->assertSee('Awaiting supplier pickup')
        ->assertSee('2026-12-31')
        ->assertSee('<script>Synthetic supplier</script>')
        ->assertDontSee('<script>Synthetic supplier</script>', escape: false)
        ->assertSee('1 Synthetic Road')
        ->assertSee('Warehouse Bay 2')
        ->assertSee('Receiving Dock A')
        ->assertSee('18 Box')
        ->assertSee('Cold-chain vehicle suitability and handling must be verified.')
        ->assertDontSee('untrusted.test')
        ->assertDontSee('synthetic-supplier-preview-key')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    if ($contactsVisible) {
        $response->assertSee('<b>Synthetic contact</b>')
            ->assertDontSee('<b>Synthetic contact</b>', escape: false)
            ->assertSee('000000555');
    } else {
        $response->assertDontSee('Synthetic contact')->assertDontSee('000000555');
    }
    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->hasHeader('X-API-Key', 'synthetic-supplier-preview-key'));
    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('dispatch', 0);
    $this->assertDatabaseCount('trip_logs', 0);
})->with([
    'dispatcher can view contact' => ['dispatcher', true],
    'fleet manager can view pickups' => ['fleet_manager', false],
]);

it('requires a Fleet session before accessing supplier pickups', function () {
    $this->get(route('reservation.supplier-pickups.index'))->assertRedirectToRoute('login');
    $this->get(route('reservation.supplier-pickups.show', 'ASN-preview-001'))->assertRedirectToRoute('login');
    Http::assertNothingSent();
});

it('denies the preview to staff without supplier pickup permission', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $this->get(route('reservation.index'))->assertOk()->assertDontSee('Supplier Pickup Preview');
    $this->get(route('reservation.supplier-pickups.index'))->assertForbidden();
    $this->get(route('reservation.supplier-pickups.show', 'ASN-preview-001'))->assertForbidden();
    Http::assertNothingSent();
})->with(['department_head', 'driver', 'it_admin']);

it('hides the link and blocks outbound requests when the supplier preview is disabled', function () {
    config(['services.log2.supplier_pickups.enabled' => false, 'services.log1.enabled' => true]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->get(route('reservation.index'))->assertOk()
        ->assertSee('LOG 1 Delivery Preview')
        ->assertDontSee('Supplier Pickup Preview');
    $this->get(route('reservation.supplier-pickups.index'))->assertStatus(503)
        ->assertSee('The supplier pickup preview is disabled.');
    $this->get(route('reservation.supplier-pickups.show', 'ASN-preview-001'))->assertStatus(503);
    Http::assertNothingSent();
});

it('paginates through Fleet links and handles an empty list', function () {
    fakeSupplierPickupPreview(page: 2, perPage: 2);
    fakeSupplierPickupPreview(empty: true);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->get(route('reservation.supplier-pickups.index', ['page' => 2, 'per_page' => 2]))->assertOk()
        ->assertSee('Page 2 of 2')
        ->assertSee(route('reservation.supplier-pickups.index', ['per_page' => 2, 'page' => 1], absolute: false))
        ->assertDontSee('untrusted.test');
    $this->get(route('reservation.supplier-pickups.index'))->assertOk()
        ->assertSee('No supplier pickups are available.');
    Http::assertSentCount(2);
});

it('rejects invalid pagination and exposes the preview through GET only', function () {
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->get(route('reservation.supplier-pickups.index', ['page' => 'https://untrusted.test', 'per_page' => 101]))
        ->assertUnprocessable();
    $this->post(route('reservation.supplier-pickups.index'))->assertStatus(405);
    Http::assertNothingSent();
});

it('renders a sanitized error when HIMS rejects the credential', function () {
    Http::fake(['https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups?per_page=25&page=1' => Http::response([
        'message' => 'synthetic-supplier-preview-key private contact text',
    ], 401)]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.supplier-pickups.index'))->assertStatus(502)
        ->assertSee('Supplier pickups are temporarily unavailable.')
        ->assertDontSee('synthetic-supplier-preview-key')
        ->assertDontSee('private contact text');
    Http::assertSentCount(1);
});

it('renders the requested supplier detail with the existing contact permission', function (string $role, bool $contactsVisible) {
    $asn = 'ASN-Detail-aB-001';
    $url = 'https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups/'.$asn;
    Http::fake([$url => Http::response(['data' => [
        'delivery_id' => $asn,
        'asn_number' => $asn,
        'delivery_type' => 'supplier_pickup',
        'purchase_order_number' => 'PO-detail-001',
        'status' => 'arrived_at_dock',
        'supplier' => ['contact_name' => '<b>Private synthetic contact</b>'],
        'items' => [],
    ]])]);
    $this->actingAs(User::factory()->create(['role' => $role]));
    $response = $this->get(route('reservation.supplier-pickups.show', $asn))->assertOk()
        ->assertSee('Supplier Pickup Details')
        ->assertSee($asn)
        ->assertSee('Back to Supplier Pickups')
        ->assertSee('Arrived At Dock')
        ->assertDontSee('synthetic-supplier-preview-key')
        ->assertDontSee('<b>Private synthetic contact</b>', escape: false);
    if ($contactsVisible) {
        $response->assertSee('<b>Private synthetic contact</b>');
    } else {
        $response->assertDontSee('Private synthetic contact');
    }
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url && $request->method() === 'GET');
})->with([['dispatcher', true], ['fleet_manager', false]]);

it('returns a safe 404 for invalid or unknown ASN details', function () {
    Http::fake(['*/fleet/supplier-pickups/ASN-missing' => Http::response(['message' => 'private supplier contact'], 404)]);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->get(route('reservation.supplier-pickups.show', 'ASN!'))->assertNotFound();
    Http::assertNothingSent();
    $this->get(route('reservation.supplier-pickups.show', 'ASN-missing'))->assertNotFound()
        ->assertSee('The requested supplier ASN could not be found.')
        ->assertDontSee('private supplier contact');
    $this->patch('/reservation/supplier-pickups/ASN-missing/status')->assertNotFound();
    Http::assertSentCount(1);
});
