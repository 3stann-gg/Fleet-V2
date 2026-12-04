<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\User;

beforeEach(function (): void {
    config(['clinical1.enabled' => true, 'clinical1.preview_enabled' => true]);
    $this->withoutVite();
});

it('allows the Fleet roles to view a list and receipt details', function (string $role): void {
    $receipt = DispatchReceipt::factory()->create();
    $this->actingAs(User::factory()->create(['role' => $role]))->get(route('reservation.clinical1-transport.index'))
        ->assertOk()->assertSeeText('Clinical 1 Patient Transport')->assertSeeText('View Details')->assertSeeText($receipt->request_ref);
    $this->get(route('reservation.clinical1-transport.show', $receipt->external_id))
        ->assertOk()->assertSeeText('Back to Requests')->assertSeeText('REQUESTED')
        ->assertSeeText('Wheelchair')->assertSeeText('Possible internal transfer')
        ->assertDontSee($receipt->payload_digest);
})->with(['dispatcher', 'fleet_manager']);

it('marks outside or incomplete locations for manual verification', function (): void {
    $receipt = DispatchReceipt::factory()->create(['destination_zone' => 'OUTSIDE']);
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))
        ->get(route('reservation.clinical1-transport.show', $receipt->external_id))
        ->assertOk()->assertSeeText('Unconfirmed outside location')->assertSeeText('capabilities require manual confirmation');
});

it('blocks preview access and hides the link from staff without the dedicated permission', function (): void {
    $receipt = DispatchReceipt::factory()->create();
    $this->get(route('reservation.clinical1-transport.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 'it_admin']));
    $this->get(route('reservation.clinical1-transport.index'))->assertForbidden();
    $this->get(route('reservation.clinical1-transport.show', $receipt->external_id))->assertForbidden();
    $this->get(route('reservation.index'))->assertOk()->assertDontSeeText('Clinical 1 Patient Transport');
});

it('hides navigation and blocks direct routes when either preview flag is off', function (string $flag): void {
    $receipt = DispatchReceipt::factory()->create();
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']));
    $this->get(route('reservation.index'))->assertOk()->assertSeeText('Clinical 1 Patient Transport');
    config([$flag => false]);
    $this->get(route('reservation.index'))->assertOk()->assertDontSeeText('Clinical 1 Patient Transport');
    $this->get(route('reservation.clinical1-transport.index'))->assertNotFound();
    $this->get(route('reservation.clinical1-transport.show', $receipt->external_id))->assertNotFound();
})->with(['clinical1.enabled', 'clinical1.preview_enabled']);
