<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\HospitalFacility;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\Clinical1\ReservationMapping;
use Database\Seeders\VehicleCapabilitySeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('assesses unknown or external zones without guessing a location or a passenger configuration', function (): void {
    $receipt = DispatchReceipt::factory()->create([
        'pickup_zone' => 'UNMAPPED', 'destination_zone' => 'OUTSIDE', 'passenger_count' => 21,
    ]);
    $assessment = app(ReservationMapping::class)->assess($receipt);

    expect($assessment['pickup'])->toBeNull()
        ->and($assessment['destination'])->toBeNull()
        ->and($assessment['vehicle_verified'])->toBeFalse()
        ->and(array_keys($assessment['blockers']))->toContain('pickup', 'destination', 'passenger_count', 'vehicle',
            'schedule', 'reservation_patient_name', 'reservation_priority');
    $this->assertDatabaseCount('reservations', 0);
});

it('requires verified active zone mappings and checks all capabilities on one ready vehicle', function (): void {
    $this->seed(VehicleCapabilitySeeder::class);
    $receipt = DispatchReceipt::factory()->create(['passenger_count' => 2, 'needs' => [
        'wheelchair' => true, 'stretcher_required' => true, 'oxygen_support' => true,
    ]]);
    $er = HospitalFacility::create(['name' => 'Synthetic ER', 'address' => '1 Test Road', 'status' => true]);
    $ward = HospitalFacility::create(['name' => 'Synthetic Ward', 'address' => '2 Test Road', 'status' => false]);
    $vehicle = Vehicle::create([
        'plate_number' => 'SYN-001', 'vehicle_type' => 'Ambulance', 'brand' => 'Synthetic', 'model' => 'Test',
        'year_model' => 2020, 'fuel_type' => 'Diesel', 'capacity' => 4,
        'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $capabilities = ['patient_transport', 'stretcher_equipped', 'oxygen_equipment_available', 'wheelchair_accessible'];
    config(['clinical1.verified_zones' => ['ER' => $er->id, 'WARD' => $ward->id]]);
    $mapper = app(ReservationMapping::class);
    expect($mapper->assess($receipt)['blockers'])->toHaveKeys(['internal_transfer', 'destination', 'vehicle']);

    $ward->update(['status' => true]);
    $vehicle->capabilities()->sync(VehicleCapability::whereIn('slug', $capabilities)->pluck('id'));
    expect($mapper->assess($receipt)['vehicle_verified'])->toBeFalse();

    $verification = ['passenger_seats' => 2, 'capabilities' => $capabilities];
    config(['clinical1.verified_vehicles' => [$vehicle->id => [...$verification, 'passenger_seats' => 1]]]);
    expect($mapper->assess($receipt)['vehicle_verified'])->toBeFalse();

    config(['clinical1.verified_vehicles' => [$vehicle->id => $verification]]);
    $assessment = $mapper->assess($receipt);
    expect($assessment['pickup']?->id)->toBe($er->id)
        ->and($assessment['destination']?->id)->toBe($ward->id)
        ->and($assessment['vehicle_verified'])->toBeTrue()
        ->and(array_keys($assessment['blockers']))->toBe(['internal_transfer', 'reservation_patient_name', 'schedule', 'reservation_priority']);

    $vehicle->capabilities()->detach(VehicleCapability::where('slug', 'oxygen_equipment_available')->value('id'));
    expect($mapper->assess($receipt)['vehicle_verified'])->toBeFalse();
});

it('uses one durable audited link per receipt and per Fleet reservation', function (): void {
    $reviewer = User::factory()->create(['role' => 'dispatcher']);
    $first = DispatchReceipt::factory()->create();
    $second = DispatchReceipt::factory()->create();
    $attributes = [
        'pickup_location' => 'Synthetic source', 'destination' => 'Synthetic destination',
        'schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00:00',
        'request_type' => 'patient_transfer', 'status' => 'Pending', 'priority' => 'routine',
    ];
    $reservation = Reservation::create($attributes + ['reservation_number' => 'SYN-CL1-FIRST']);
    $other = Reservation::create($attributes + ['reservation_number' => 'SYN-CL1-SECOND']);
    $link = ['receipt_id' => $first->id, 'reservation_id' => $reservation->id, 'reviewed_by' => $reviewer->id];
    DB::table('clinical1_reservation_links')->insert($link);

    expect(fn () => DB::table('clinical1_reservation_links')->insert([...$link, 'reservation_id' => $other->id]))
        ->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => DB::table('clinical1_reservation_links')->insert([...$link, 'receipt_id' => $second->id]))
        ->toThrow(UniqueConstraintViolationException::class);

    $assessment = app(ReservationMapping::class)->assess($first);
    expect($assessment['linked_reservation']?->id)->toBe($reservation->id)
        ->and($assessment['blockers'])->toHaveKey('linked_reservation')
        ->and($first->fresh()->request_ref)->toBe($first->request_ref)
        ->and($first->fresh()->external_id)->toBe($first->external_id);
    $this->assertDatabaseCount('clinical1_reservation_links', 1);
    $this->assertDatabaseHas('clinical1_reservation_links', $link);

    config(['clinical1.enabled' => true, 'clinical1.preview_enabled' => true]);
    $this->withoutVite()->actingAs($reviewer)->get(route('reservation.clinical1-transport.show', $first->external_id))
        ->assertOk()->assertSeeText($first->external_id)->assertSeeText('Scheduling blocked')
        ->assertSeeText('Linked Fleet reservation')->assertSeeText('SYN-CL1-FIRST');
});
