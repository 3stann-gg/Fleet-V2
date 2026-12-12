<?php

use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/*
| Phase 8A (R-21): no Fleet migration creates the legacy `shipments` table. LOG1 deliveries are booked
| through reservation/log1-deliveries and log1_delivery_reservations. The legacy numeric-shipment path
| in ReservationController::store stays available where a shipments table exists (see
| Log1DeliveryBookingTest), but on a schema without it the request must fail with a safe message
| instead of exposing SQL, connection details or PHP errors.
*/

beforeEach(function () {
    Http::preventStrayRequests();
});

/** @return array<string, mixed> */
function p8sSupplyDelivery(array $overrides = []): array
{
    return array_merge([
        'request_type' => 'medical_supply_delivery',
        'schedule_date' => '2026-12-30',
        'schedule_time' => '13:15',
        'priority' => 'urgent',
    ], $overrides);
}

it('confirms the fresh migrated schema has no shipments table', function () {
    expect(Schema::hasTable('shipments'))->toBeFalse()
        ->and(Schema::hasColumn('reservations', 'shipment_id'))->toBeTrue();
});

it('rejects a legacy shipment reservation without the shipments table and exposes no SQL', function () {
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));

    $response = $this->postJson(route('reservation.store'), p8sSupplyDelivery(['shipment_id' => 1801]))
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Logistics shipment records are not available in this installation. Book the delivery from LOG1 Deliveries.');

    expect($response->getContent())->not->toContain('SQLSTATE')
        ->not->toContain('select ')
        ->not->toContain('Connection:')
        ->and(Reservation::query()->count())->toBe(0);
});

it('rejects a supply delivery without a shipment with a clear message instead of a PHP error', function () {
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));

    $response = $this->postJson(route('reservation.store'), p8sSupplyDelivery())
        ->assertStatus(422)
        ->assertJsonPath('message', 'Select a Logistics shipment, or book the delivery from LOG1 Deliveries.');

    expect($response->getContent())->not->toContain('Undefined array key')
        ->and(Reservation::query()->count())->toBe(0);
});
