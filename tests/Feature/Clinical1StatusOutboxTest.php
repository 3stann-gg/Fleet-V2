<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Clinical1\StatusEvent;
use App\Services\Clinical1\StatusOutbox;
use App\Services\Clinical1\StatusWebhookClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->receipt = DispatchReceipt::factory()->create();
    $this->reservation = Reservation::create([
        'reservation_number' => 'SYN-OUTBOX', 'request_type' => 'patient_transfer', 'status' => 'Pending',
        'priority' => 'routine', 'pickup_location' => 'Test pickup', 'destination' => 'Test destination',
        'schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00',
    ]);
    DB::table('clinical1_reservation_links')->insert([
        'receipt_id' => $this->receipt->id, 'reservation_id' => $this->reservation->id,
        'reviewed_by' => User::factory()->create()->id,
    ]);
    config(['clinical1.enabled' => true, 'clinical1.status_outbox_enabled' => true,
        'clinical1.status_webhook_enabled' => true, 'clinical1.lifecycle_delivery_approved' => true,
        'clinical1.boarding_delivery_approved' => true, 'clinical1.api_base_url' => 'https://clinic.example.invalid',
        'clinical1.webhook_api_key' => 'synthetic-key', 'clinical1.webhook_signing_secret' => 'synthetic-signing-secret']);
    Http::preventStrayRequests();
    $this->outbox = app(StatusOutbox::class);
    $this->client = app(StatusWebhookClient::class);
    $this->approve = function (): void {
        $this->reservation->update(['status' => 'Approved']);
        $this->outbox->recordApproval($this->reservation);
    };
    $this->pickup = function (): void {
        $event = new StatusEvent((string) Str::uuid(), $this->receipt->external_id, 'ACCEPTED', 'DISPATCHED');
        DB::table('clinical1_status_outbox')->insert([
            'receipt_id' => $this->receipt->id, 'event_id' => $event->eventId, 'status' => $event->status,
            'body' => $event->body(), 'available_at' => now(), 'delivered_at' => now(),
        ]);
        $this->receipt->forceFill(['pickup_arrived_at' => now()])->save();
        $this->outbox->recordPickupArrival($this->receipt);
    };
});

it('enqueues real approval and requires a durable departure predecessor before recording pickup', function (): void {
    Http::fake();
    $this->outbox->recordApproval($this->reservation);
    $this->receipt->forceFill(['pickup_arrived_at' => now()])->save();
    $this->outbox->recordPickupArrival($this->receipt);
    $this->assertDatabaseCount('clinical1_status_outbox', 0);

    DB::beginTransaction();
    ($this->approve)();
    $this->assertDatabaseCount('clinical1_status_outbox', 1);
    DB::rollBack();
    $this->assertDatabaseCount('clinical1_status_outbox', 0);

    $this->reservation->refresh();
    ($this->approve)();
    $this->outbox->recordApproval($this->reservation);
    expect(DB::table('clinical1_status_outbox')->pluck('status')->all())->toBe(['ACCEPTED']);
    ($this->pickup)();
    $this->outbox->recordPickupArrival($this->receipt);
    expect(DB::table('clinical1_status_outbox')->orderBy('id')->pluck('status')->all())->toBe(['ACCEPTED', 'DISPATCHED', 'ARRIVED']);
    Http::assertNothingSent();
});

it('keeps delivery disabled until both switches are enabled and retries exact signed bytes in order', function (): void {
    $this->freezeTime();
    Http::fakeSequence()->pushStatus(503)->push([
        'success' => true, 'data' => ['status' => 'ACCEPTED'], 'request_id' => 'synthetic-1',
    ])->push(['success' => true, 'data' => ['status' => 'ARRIVED'], 'request_id' => 'synthetic-2']);
    ($this->approve)();
    ($this->pickup)();

    config(['clinical1.status_webhook_enabled' => false]);
    expect($this->outbox->deliverNext($this->client))->toBeFalse();
    Http::assertNothingSent();
    config(['clinical1.status_webhook_enabled' => true]);
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeFalse();
    $this->travel(31)->seconds();
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeFalse();

    [[$first], [$retry], [$successor]] = Http::recorded()->all();
    expect($first->body())->toBe($retry->body())->not->toBe($successor->body())
        ->and($first->header('X-Webhook-Timestamp'))->not->toBe($retry->header('X-Webhook-Timestamp'))
        ->and($retry->hasHeader('Authorization'))->toBeFalse();
    foreach ([$first, $retry, $successor] as $request) {
        $timestamp = $request->header('X-Webhook-Timestamp')[0];
        expect($request->header('X-Webhook-Signature'))->toBe([hash_hmac('sha256', $timestamp.'.'.$request->body(), 'synthetic-signing-secret')]);
    }
    expect(DB::table('clinical1_status_outbox')->whereNotNull('delivered_at')->count())->toBe(3);
});

it('captures a single signed boarding event and holds completion until the boarding acknowledgement', function (): void {
    $this->freezeTime();
    $this->receipt->forceFill([
        'pickup_departed_at' => now(), 'pickup_arrived_at' => now(), 'boarded_at' => now(), 'safe_delivered_at' => now(),
    ])->save();
    ($this->approve)();
    $this->outbox->recordPickupDeparture($this->receipt);
    $this->outbox->recordPickupArrival($this->receipt);
    $this->outbox->recordBoarding($this->receipt);
    $this->outbox->recordBoarding($this->receipt);
    $this->outbox->recordSafeDelivery($this->receipt);
    $events = DB::table('clinical1_status_outbox')->orderBy('id')->get();
    expect($events->pluck('status')->all())->toBe(['ACCEPTED', 'DISPATCHED', 'ARRIVED', 'BOARDING', 'COMPLETED']);

    Http::fakeSequence()->push(['success' => true, 'data' => ['status' => 'ACCEPTED'], 'request_id' => 'synthetic-1'])
        ->push(['success' => true, 'data' => ['status' => 'DISPATCHED'], 'request_id' => 'synthetic-2'])
        ->push(['success' => true, 'data' => ['status' => 'ARRIVED'], 'request_id' => 'synthetic-3'])
        ->pushStatus(503)
        ->push(['success' => true, 'data' => ['event_type' => 'PATIENT_BOARDED', 'event_id' => $events[3]->event_id], 'request_id' => 'synthetic-4'])
        ->push(['success' => true, 'data' => ['status' => 'COMPLETED'], 'request_id' => 'synthetic-5']);
    config(['clinical1.boarding_delivery_approved' => false]);
    expect($this->outbox->deliverNext($this->client))->toBeFalse();
    Http::assertNothingSent();
    config(['clinical1.boarding_delivery_approved' => true]);
    for ($index = 0; $index < 3; $index++) {
        expect($this->outbox->deliverNext($this->client))->toBeTrue();
    }
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeFalse();
    $this->travel(31)->seconds();
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and($this->outbox->deliverNext($this->client))->toBeFalse();

    foreach ([3, 4] as $index) {
        [$request] = Http::recorded()[$index];
        expect($request->url())->toBe('https://clinic.example.invalid/api/v1/integrations/vrds/webhooks/transport-events')
            ->and($request->body())->toBe($events[3]->body)
            ->and($request->data())->toBe([
                'event_id' => $events[3]->event_id,
                'external_id' => $this->receipt->external_id,
                'event_type' => 'PATIENT_BOARDED',
                'boarded_at' => $this->receipt->boarded_at->utc()->toIso8601String(),
            ])->and($request->header('X-Webhook-Signature'))->toBe([
                hash_hmac('sha256', $request->header('X-Webhook-Timestamp')[0].'.'.$request->body(), 'synthetic-signing-secret'),
            ]);
    }
});

it('withholds unsupported statuses and rejects stored payloads outside the signed event contract', function (): void {
    Http::fake();
    ($this->approve)();
    $event = DB::table('clinical1_status_outbox')->first();
    DB::table('clinical1_status_outbox')->where('id', $event->id)->update(['body' => '{"status":"ACCEPTED"}']);
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and(DB::table('clinical1_status_outbox')->where('id', $event->id)->value('failure_code'))->toBe('reconciliation_required');
    DB::table('clinical1_status_outbox')->where('id', $event->id)->update([
        'status' => 'CANCELLED', 'failed_at' => null, 'failure_code' => null,
    ]);
    expect($this->outbox->deliverNext($this->client))->toBeFalse();

    $legacyDeparture = new StatusEvent($event->event_id, $this->receipt->external_id, 'ACCEPTED', 'DISPATCHED');
    DB::table('clinical1_status_outbox')->where('id', $event->id)->update([
        'status' => 'DISPATCHED', 'body' => $legacyDeparture->body(),
    ]);
    expect($this->outbox->deliverNext($this->client))->toBeTrue()
        ->and(DB::table('clinical1_status_outbox')->where('id', $event->id)->value('failure_code'))->toBe('reconciliation_required');
    Http::assertNothingSent();
});

it('dead letters permanent or exhausted failures without sending successors', function (bool $retryable): void {
    Http::fake(fn () => Http::response('synthetic private upstream reply', $retryable ? 503 : 409));
    ($this->approve)();
    ($this->pickup)();
    $attempts = $retryable ? 5 : 1;
    for ($i = 0; $i < $attempts; $i++) {
        expect($this->outbox->deliverNext($this->client))->toBeTrue();
        $this->travel(31)->minutes();
    }
    expect($this->outbox->deliverNext($this->client))->toBeFalse();
    Http::assertSentCount($attempts);
    $event = DB::table('clinical1_status_outbox')->where('status', 'ACCEPTED')->first();
    expect($event->attempts)->toBe($attempts)
        ->and($event->failed_at)->not->toBeNull()
        ->and($event->failure_code)->toBe($retryable ? 'attempts_exhausted' : 'reconciliation_required');
    $this->artisan('clinical1:deliver-status --inspect')->expectsOutputToContain($event->event_id)->assertSuccessful();
    $this->artisan('clinical1:deliver-status', ['--reconcile-acknowledged' => $event->event_id])->assertFailed();
    $this->artisan('clinical1:deliver-status', [
        '--reconcile-acknowledged' => $event->event_id, '--confirmed-status' => 'ARRIVED', '--evidence-ref' => 'SYN-CHANGE',
    ])->assertFailed();
    $this->artisan('clinical1:deliver-status', [
        '--reconcile-acknowledged' => $event->event_id, '--confirmed-status' => 'ACCEPTED', '--evidence-ref' => 'SYN-CHANGE',
    ])->assertSuccessful();
    Http::assertSentCount($attempts);
    expect(DB::table('clinical1_status_outbox')->where('id', $event->id)->value('failure_code'))->toBe('operator_reconciled');
    Http::fake(fn () => Http::response(['success' => true, 'data' => ['status' => 'ARRIVED'], 'request_id' => 'synthetic-reconciled']));
    expect($this->outbox->deliverNext($this->client))->toBeTrue();
})->with([true, false]);
