<?php

use App\Exceptions\Log1ApiException;
use App\Services\Log1DeliveryClient;
use App\Services\SupplierPickupClient;
use App\Services\SupplierPickupPoller;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

function supplierPollUrl(int $page = 1, int $perPage = 2): string
{
    return 'https://supply.djnrmhs.com/api/v1/integrations/fleet/supplier-pickups?per_page='.$perPage.'&page='.$page;
}

function supplierPollPage(array $ids, int $page = 1, int $total = 0, int $perPage = 2): array
{
    $offset = ($page - 1) * $perPage;

    return [
        'current_page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'last_page' => max(1, (int) ceil($total / $perPage)),
        'from' => $ids === [] ? null : $offset + 1,
        'to' => $ids === [] ? null : $offset + count($ids),
        'next_page_url' => 'https://untrusted.test/fleet/supplier-pickups',
        'data' => array_map(fn (string $id): array => [
            'delivery_id' => $id,
            'asn_number' => $id,
            'purchase_order_number' => 'PO-001',
            'delivery_type' => 'supplier_pickup',
            'status' => 'in_transit',
            'is_cold_chain' => false,
            'supplier' => ['contact_name' => 'private-synthetic-contact'],
            'items' => [],
        ], $ids),
    ];
}

beforeEach(function () {
    config([
        'services.log1.enabled' => false,
        'services.log1.outbound.base_url' => 'https://supply.djnrmhs.com/api/v1/integrations',
        'services.log1.outbound.key' => 'synthetic-supplier-poll-key',
        'services.log2.supplier_pickups.enabled' => false,
        'services.log2.supplier_pickups.polling_enabled' => true,
        'services.log2.supplier_pickups.poll_interval_seconds' => 120,
        'services.log2.supplier_pickups.poll_page_size' => 2,
        'services.log2.supplier_pickups.poll_max_pages' => 5,
    ]);
    Http::preventStrayRequests();
});

it('schedules the default poll on odd UTC minutes and respects the independent flag and configured cadence', function () {
    $event = collect(Schedule::events())->first(fn ($event): bool => str_contains($event->command, 'log2:supplier-pickups:poll'));
    expect($event->expression)->toBe('1-59/2 * * * *');

    $this->travelTo(now()->utc()->setTime(12, 1));
    expect($event->filtersPass(app()))->toBeTrue();
    $this->travel(1)->minute();
    expect($event->filtersPass(app()))->toBeFalse();
    $this->travel(1)->minute();
    expect($event->filtersPass(app()))->toBeTrue();

    config(['services.log2.supplier_pickups.poll_interval_seconds' => 240]);
    expect(SupplierPickupPoller::due())->toBeFalse();
    $this->travel(2)->minutes();
    expect(SupplierPickupPoller::due())->toBeTrue();
    config(['services.log2.supplier_pickups.polling_enabled' => false]);
    expect(SupplierPickupPoller::due())->toBeFalse();
    Http::assertNothingSent();
});

it('scans multiple active pages with the preview off and persists only operational metadata', function () {
    Http::fake([
        supplierPollUrl() => Http::response(supplierPollPage(['001', '1'], total: 3)),
        supplierPollUrl(2) => Http::response(supplierPollPage(['ASN-aB-3'], 2, 3)),
    ]);

    $this->artisan('log2:supplier-pickups:poll')->expectsOutputToContain('"result":"complete"')->assertSuccessful();
    $state = app(SupplierPickupPoller::class)->status();
    expect($state['last_attempted_at'])->not->toBeNull()
        ->and($state['last_complete_at'])->not->toBeNull()
        ->and($state['last_complete_count'])->toBe(3)
        ->and($state['last_scan_count'])->toBe(3)
        ->and($state['last_error'])->toBeNull()
        ->and($state['duration_ms'])->toBeInt()
        ->and(json_encode($state))->not->toContain('private-synthetic-contact', 'synthetic-supplier-poll-key', 'ASN-aB-3');
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('dispatch', 0);
    $this->assertDatabaseCount('trip_logs', 0);
});

it('marks an empty page as a complete scan and lets operators read status without a request', function () {
    Http::fake([supplierPollUrl() => Http::response(supplierPollPage([]))]);
    $this->artisan('log2:supplier-pickups:poll')->assertSuccessful();
    $this->artisan('log2:supplier-pickups:poll', ['--status' => true])
        ->expectsOutputToContain('"last_complete_count":0')
        ->assertSuccessful();
    Http::assertSentCount(1);
});

it('stops partial scans without advancing the last complete scan', function (array $first, ?array $second, int $maxPages, string $error) {
    Http::fake([
        supplierPollUrl() => Http::sequence()->push(supplierPollPage([]))->push($first),
        supplierPollUrl(2) => Http::response($second),
    ]);
    $poller = app(SupplierPickupPoller::class);
    expect($poller->poll())->toBe('complete');
    $complete = $poller->status()['last_complete_at'];
    $this->travel(1)->minute();
    config(['services.log2.supplier_pickups.poll_max_pages' => $maxPages]);

    $this->artisan('log2:supplier-pickups:poll')->expectsOutputToContain($error)->assertFailed();
    $state = $poller->status();
    expect($state['outcome'])->toBe('incomplete')
        ->and($state['last_error'])->toBe($error)
        ->and($state['last_complete_at'])->toBe($complete)
        ->and($state['last_complete_count'])->toBe(0)
        ->and($state['last_attempted_at'])->not->toBe($complete);
    Http::assertSentCount($second === null ? 2 : 3);
})->with([
    'duplicate ASN across pages' => [supplierPollPage(['A', 'B'], total: 3), supplierPollPage(['A'], 2, 3), 5, 'SUPPLIER_PICKUP_SCAN_DUPLICATE_ASN'],
    'changed total' => [supplierPollPage(['A', 'B'], total: 3), supplierPollPage(['C', 'D'], 2, 4), 5, 'SUPPLIER_PICKUP_SCAN_CHANGED'],
    'short page' => [supplierPollPage(['A', 'B'], total: 3), supplierPollPage([], 2, 3), 5, 'SUPPLIER_PICKUP_SCAN_INCOMPLETE'],
    'page bound exceeded' => [supplierPollPage(['A', 'B'], total: 3), null, 1, 'SUPPLIER_PICKUP_SCAN_PAGE_LIMIT'],
]);

it('skips disabled and overlapping polls without mutating scan state or contacting HIMS', function () {
    $poller = app(SupplierPickupPoller::class);
    config(['services.log2.supplier_pickups.polling_enabled' => false, 'services.log2.supplier_pickups.enabled' => true]);
    expect($poller->poll())->toBe('disabled');
    config(['services.log2.supplier_pickups.polling_enabled' => true]);
    $lock = Cache::lock(SupplierPickupPoller::LOCK_KEY, 120);
    expect($lock->get())->toBeTrue();
    try {
        expect($poller->poll())->toBe('overlapping')
            ->and($poller->status()['last_attempted_at'])->toBeNull();
    } finally {
        $lock->release();
    }
    Http::assertNothingSent();
});

it('rejects unsafe polling bounds without calling HIMS', function (array $settings) {
    config($settings);
    $this->artisan('log2:supplier-pickups:poll')->expectsOutputToContain('SUPPLIER_PICKUP_POLL_CONFIG_INVALID')->assertFailed();
    Http::assertNothingSent();
})->with([
    [['services.log2.supplier_pickups.poll_page_size' => 101]],
    [['services.log2.supplier_pickups.poll_max_pages' => 11]],
]);

it('records sanitized upstream errors with a single attempt', function (int $status, string $code) {
    Http::fake([supplierPollUrl() => Http::response(['message' => 'synthetic-supplier-poll-key private-synthetic-contact'], $status)]);
    $poller = app(SupplierPickupPoller::class);
    expect($poller->poll())->toBe('failed')
        ->and($poller->status()['last_error'])->toBe($code)
        ->and($poller->status()['last_complete_at'])->toBeNull()
        ->and(json_encode($poller->status()))->not->toContain('synthetic-supplier-poll-key', 'private-synthetic-contact');
    Http::assertSentCount(1);
})->with([
    [401, 'LOG1_API_AUTHENTICATION_FAILED'],
    [422, 'LOG1_API_UNAVAILABLE'],
    [503, 'LOG1_API_UNAVAILABLE'],
]);

it('stops on an HIMS timeout and releases the execution lock', function () {
    Http::fake([supplierPollUrl() => Http::sequence()->pushFailedConnection('synthetic-supplier-poll-key')->push(supplierPollPage([]))]);
    $poller = app(SupplierPickupPoller::class);
    expect($poller->poll())->toBe('failed')
        ->and($poller->status()['last_error'])->toBe('LOG1_API_CONNECTION_FAILED')
        ->and($poller->poll())->toBe('complete');
});

it('respects Retry-After across polls and preview requests without in-run retries', function (string $format, int $wait) {
    $this->travelTo(now()->utc()->startOfSecond());
    $header = match ($format) {
        'seconds' => (string) $wait,
        'date' => gmdate(DATE_RFC7231, now()->timestamp + $wait),
        default => 'invalid',
    };
    Http::fake([supplierPollUrl() => Http::sequence()
        ->push([], 429, ['Retry-After' => $header])
        ->push(supplierPollPage([]))]);
    $poller = app(SupplierPickupPoller::class);
    expect($poller->poll())->toBe('failed')
        ->and($poller->status()['last_error'])->toBe('LOG1_API_RATE_LIMITED')
        ->and($poller->status()['retry_after_until'])->toBe(gmdate(DATE_ATOM, now()->timestamp + $wait));
    $attempt = $poller->status()['last_attempted_at'];
    $this->travel($wait - 1)->seconds();
    expect($poller->poll())->toBe('backoff')
        ->and($poller->status()['last_attempted_at'])->toBe($attempt);
    config(['services.log2.supplier_pickups.enabled' => true]);
    expect(fn () => app(SupplierPickupClient::class)->listPickups(1, 2))->toThrow(
        fn (Log1ApiException $error) => expect($error->errorCode)->toBe('LOG1_API_RATE_LIMITED'),
    );
    Http::assertSentCount(1);
    $this->travel(1)->second();
    expect($poller->poll())->toBe('complete')
        ->and($poller->status()['retry_after_until'])->toBeNull();
    Http::assertSentCount(2);
})->with([['seconds', 89], ['date', 95], ['invalid', 120]]);

it('shares a rolling 60-request budget with LOG 1 and counts its retry attempts', function () {
    $this->travelTo(now()->utc()->setTime(12, 0, 59));
    config(['services.log1.enabled' => true, 'services.log2.supplier_pickups.enabled' => true]);
    Http::fake([
        supplierPollUrl() => Http::response(supplierPollPage([])),
        'https://supply.djnrmhs.com/api/v1/integrations/fleet/deliveries?per_page=25&page=1' => Http::sequence()
            ->push([], 503)->push(supplierPollPage([], perPage: 25)),
    ]);
    $supplier = app(SupplierPickupClient::class);
    for ($i = 0; $i < 58; $i++) {
        $supplier->listPickups(1, 2);
    }
    app(Log1DeliveryClient::class)->listDeliveries();
    $this->travel(1)->second();
    expect(app(SupplierPickupPoller::class)->poll())->toBe('failed')
        ->and(app(SupplierPickupPoller::class)->status()['last_error'])->toBe('LOG1_API_RATE_LIMITED');
    Http::assertSentCount(60);
    $this->travel(60)->seconds();
    expect(app(SupplierPickupPoller::class)->poll())->toBe('complete');
    Http::assertSentCount(61);
});
