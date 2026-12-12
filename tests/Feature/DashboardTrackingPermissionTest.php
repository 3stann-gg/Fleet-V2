<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
});

it('exposes vehicle tracking to the dashboard only for roles the tracking endpoint authorizes', function (string $role) {
    $user = User::factory()->create(['role' => $role, 'department' => 'Synthetic Operations']);
    $canView = $user->can('vehicles.view');

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertViewHas('dashboardPermissions', fn (array $permissions): bool => $permissions['canViewVehicleTracking'] === $canView);

    $this->actingAs($user)->getJson(route('tracking.vehicles'))
        ->assertStatus($canView ? 200 : 403);
})->with(['fleet_manager', 'dispatcher', 'maintenance', 'it_admin', 'department_head']);

it('keeps the department head dashboard without tracking access and the endpoint denied', function () {
    $departmentHead = User::factory()->create(['role' => 'department_head', 'department' => 'Synthetic Operations']);

    $this->actingAs($departmentHead)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('"canViewVehicleTracking":false', false);

    $this->actingAs($departmentHead)->getJson(route('tracking.vehicles'))->assertForbidden();
});

it('keeps tracking available to a fleet manager dashboard', function () {
    $fleetManager = User::factory()->create(['role' => 'fleet_manager']);

    $this->actingAs($fleetManager)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('"canViewVehicleTracking":true', false);

    $this->actingAs($fleetManager)->getJson(route('tracking.vehicles'))->assertOk();
});
