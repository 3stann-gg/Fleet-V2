<?php

use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;

/*
| Phase 8A (R-14): /reports/data feeds the on-screen reports, browser PDF/print and the server CSV.
| None of them use driver contact or licence details, reservation contact details or fuel receipt
| and payment details, so the endpoint must not serialize them. This also stops the Maintenance
| role, which has no Drivers module access, from receiving driver personal data through vehicle
| and fuel relations. reports.view and reports.export stay separate and unchanged.
*/

/** @return array<string, string> */
function p8rSecrets(): array
{
    return [
        'license' => 'P8R-LICENSE-7731',
        'contact' => '0917-P8R-5550',
        'email' => 'p8r.driver@example.test',
        'address' => 'P8R Synthetic Street',
        'emergency' => 'P8R Emergency Contact',
        'driver_notes' => 'P8R private driver note',
        'photo' => 'drivers/p8r-photo.jpg',
        'reservation_contact' => '0918-P8R-4440',
        'reservation_notes' => 'P8R private reservation note',
        'receipt' => 'P8R-RECEIPT-0042',
        'fuel_notes' => 'P8R private fuel note',
    ];
}

function p8rSeed(): void
{
    $secrets = p8rSecrets();
    $linkedUser = User::factory()->create(['role' => 'driver']);
    $vehicle = Vehicle::query()->forceCreate([
        'plate_number' => 'P8R-1001', 'vehicle_type' => 'Service Vehicle', 'brand' => 'Report', 'model' => 'Scope',
        'capacity' => 4, 'powertrain_type' => 'diesel', 'fuel_type' => 'Diesel', 'tank_capacity' => 60,
        'current_fuel' => 30, 'current_odometer' => 1000, 'status' => 'Available', 'department' => 'Operations',
    ]);
    $driver = Driver::query()->forceCreate([
        'first_name' => 'Reportable', 'last_name' => 'Driver', 'license_number' => $secrets['license'],
        'license_class' => 'Professional', 'license_expiry' => '2027-12-31', 'contact_number' => $secrets['contact'],
        'email' => $secrets['email'], 'address' => $secrets['address'], 'emergency_contact' => $secrets['emergency'],
        'notes' => $secrets['driver_notes'], 'photo' => $secrets['photo'], 'status' => 'Available',
        'assigned_vehicle_id' => $vehicle->id, 'user_id' => $linkedUser->id,
    ]);
    $reservation = Reservation::query()->forceCreate([
        'reservation_number' => 'P8R-RES-1', 'patient_name' => 'Reportable Patient', 'request_type' => 'patient_transfer',
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'pickup_location' => 'Ward A', 'destination' => 'Ward B',
        'schedule_date' => '2026-12-10', 'schedule_time' => '09:00:00', 'priority' => 'normal', 'status' => 'Completed',
        'contact_number' => $secrets['reservation_contact'], 'notes' => $secrets['reservation_notes'], 'department' => 'Operations',
        'requested_by' => User::factory()->create(['role' => 'department_head', 'name' => 'Requesting Head'])->id,
    ]);
    Dispatch::query()->forceCreate([
        'dispatch_number' => 'P8R-DSP-1', 'reservation_id' => $reservation->id, 'dispatch_date' => '2026-12-10',
        'departure_time' => '09:00:00', 'trip_status' => 'Completed',
    ]);
    Maintenance::query()->forceCreate([
        'maintenance_number' => 'P8R-MNT-1', 'vehicle_id' => $vehicle->id, 'maintenance_type' => 'Preventive',
        'description' => 'Oil change', 'maintenance_date' => '2026-12-09', 'status' => 'Completed', 'cost' => 1500,
    ]);
    FuelLog::query()->forceCreate([
        'fuel_number' => 'P8R-FUEL-1', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'fuel_amount' => 20,
        'cost_per_liter' => 60, 'cost' => 1200, 'odometer' => 1000, 'date' => '2026-12-09', 'refuel_time' => '08:00:00',
        'fuel_type' => 'Diesel', 'receipt_number' => $secrets['receipt'], 'payment_method' => 'Cash', 'notes' => $secrets['fuel_notes'],
    ]);
}

it('never serializes driver, reservation or fuel personal and payment details in report data', function (string $role) {
    p8rSeed();

    $response = $this->actingAs(User::factory()->create(['role' => $role]))
        ->getJson(route('reports.data'))
        ->assertOk();

    $content = $response->getContent();
    foreach (p8rSecrets() as $label => $secret) {
        expect(str_contains($content, $secret))->toBeFalse("{$label} leaked to {$role}");
    }
    expect(str_contains($content, 'Reportable Patient'))->toBeFalse("patient name leaked to {$role}");
    foreach (['license_number', 'contact_number', 'emergency_contact', 'receipt_number', 'payment_method', 'user_id', 'patient_name'] as $field) {
        expect(str_contains($content, '"'.$field.'"'))->toBeFalse("{$field} key serialized for {$role}");
    }
})->with(['fleet_manager', 'it_admin', 'dispatcher', 'maintenance']);

it('keeps the fields the report views, browser exports and server CSV use', function () {
    p8rSeed();

    $data = $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))
        ->getJson(route('reports.data'))
        ->assertOk()
        ->json();

    expect($data['drivers'][0])->toHaveKeys(['id', 'first_name', 'last_name', 'status', 'assigned_vehicle_id', 'vehicle'])
        ->and($data['vehicles'][0])->toHaveKeys(['id', 'plate_number', 'brand', 'model', 'vehicle_type', 'department', 'status', 'drivers'])
        ->and($data['vehicles'][0]['drivers'][0])->toHaveKeys(['first_name', 'last_name'])
        ->and($data['reservations'][0])->toHaveKeys(['reservation_number', 'requester', 'pickup_location', 'destination', 'schedule_date', 'status', 'driver'])
        // The Requester column shows who requested the trip; patient names never reach report roles.
        ->and($data['reservations'][0])->not->toHaveKey('patient_name')
        ->and($data['reservations'][0]['requester'])->toBe(['id' => $data['reservations'][0]['requested_by'], 'name' => 'Requesting Head'])
        ->and($data['dispatches'][0])->toHaveKeys(['dispatch_number', 'dispatch_date', 'trip_status', 'reservation'])
        ->and($data['maintenance'][0])->toHaveKeys(['maintenance_number', 'maintenance_type', 'maintenance_date', 'status', 'cost'])
        ->and($data['fuel'][0])->toHaveKeys(['fuel_number', 'fuel_amount', 'cost_per_liter', 'cost', 'odometer', 'date', 'fuel_type', 'fuel_station', 'driver'])
        ->and($data['fuel'][0]['driver'])->toHaveKeys(['first_name', 'last_name']);
});

it('keeps Maintenance report scope to vehicles, maintenance and fuel without driver personal data', function () {
    p8rSeed();

    $data = $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->getJson(route('reports.data'))
        ->assertOk()
        ->json();

    expect($data['reservations'])->toBe([])->and($data['dispatches'])->toBe([])->and($data['drivers'])->toBe([])
        ->and($data['fuel'][0]['driver'])->not->toHaveKeys(['license_number', 'contact_number', 'email', 'address', 'emergency_contact', 'notes', 'photo', 'user_id'])
        ->and($data['vehicles'][0]['drivers'][0])->not->toHaveKeys(['license_number', 'contact_number', 'email', 'address', 'emergency_contact', 'notes', 'photo', 'user_id']);
});
