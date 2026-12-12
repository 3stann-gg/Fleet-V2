<?php

use App\Models\Driver;
use App\Models\DriverVehicleQualification;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use App\Services\DispatchSuitabilityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
});

/**
 * A fleet of n vehicles, each with its assigned qualified driver and an Approved reservation,
 * varied so that the suitability branches are reached: maintenance plans, an expired
 * registration, an expired licence, an unavailable driver and overlapping schedules.
 */
function cpqFleet(int $n, string $prefix): Reservation
{
    $requester = User::factory()->create(['role' => 'dispatcher']);
    $first = null;

    for ($i = 0; $i < $n; $i++) {
        $vehicle = Vehicle::query()->create([
            'plate_number' => sprintf('%s-%04d', $prefix, $i), 'vehicle_type' => 'Service Vehicle', 'lto_vehicle_category' => 'M1',
            'brand' => 'Synthetic', 'model' => 'Scale', 'capacity' => 4, 'fuel_type' => 'Gasoline', 'powertrain_type' => 'gasoline',
            'tank_capacity' => 50, 'current_fuel' => 40, 'current_odometer' => 1000 + $i, 'transmission_type' => 'automatic',
            'registration_expiry' => $i === 1 ? now()->subDay()->toDateString() : now()->addYear()->toDateString(),
            'insurance_expiry' => now()->addYear()->toDateString(), 'status' => 'Available', 'readiness_status' => 'ready',
        ]);
        $driver = Driver::query()->create([
            'first_name' => 'Scale', 'last_name' => $prefix.$i, 'license_number' => sprintf('%s-LIC-%04d', $prefix, $i),
            'license_class' => 'Professional', 'clutch_authorization' => 'AT', 'contact_number' => '09000000000',
            'license_expiry' => $i === 2 ? now()->subDay()->toDateString() : now()->addYear()->toDateString(),
            'status' => $i === 3 ? 'On Leave' : 'Available', 'assigned_vehicle_id' => $vehicle->id,
        ]);
        $driver->licenseCodes()->create(['code' => 'B']);
        DriverVehicleQualification::query()->create(['driver_id' => $driver->id, 'vehicle_type' => 'Service Vehicle']);

        if ($i % 2 === 0) {
            VehicleMaintenancePlan::query()->create([
                'vehicle_id' => $vehicle->id, 'plan_type' => VehicleMaintenancePlan::TYPE_PERIODIC,
                'status' => VehicleMaintenancePlan::STATUS_ACTIVE, 'vehicle_condition' => 'brand_new',
                'time_interval_value' => 6, 'time_interval_unit' => 'months', 'mileage_interval_km' => 5000,
                'basis_source' => 'synthetic', 'basis_reference' => 'Synthetic schedule',
                'anchor_date' => now()->subMonths($i === 0 ? 7 : 2)->toDateString(), 'anchor_odometer' => 500,
            ]);
        }

        $reservation = Reservation::query()->create([
            'reservation_number' => sprintf('%s-RSV-%04d', $prefix, $i), 'requested_by' => $requester->id,
            'request_type' => 'Administrative Trip', 'department' => 'Synthetic Operations',
            'pickup_location' => 'Synthetic Origin', 'destination' => 'Synthetic Destination',
            'schedule_date' => now()->addDay()->toDateString(), 'schedule_time' => $i === 4 ? '09:30:00' : sprintf('%02d:00:00', 9 + $i),
            'priority' => 'Normal', 'status' => 'Approved', 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
        ]);
        $first ??= $reservation;
    }

    return $first;
}

function cpqQueryCount(Reservation $reservation): int
{
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    app(DispatchSuitabilityService::class)->comparePairs($reservation->fresh());

    return $count;
}

it('keeps the query count of the candidate comparison independent of the number of pairs', function () {
    $smallFleet = cpqFleet(4, 'CPS');
    $small = cpqQueryCount($smallFleet);

    DB::table('reservations')->delete();
    DB::table('vehicle_maintenance_plans')->delete();
    DB::table('driver_vehicle_qualifications')->delete();
    DB::table('driver_license_codes')->delete();
    DB::table('drivers')->delete();
    DB::table('vehicles')->delete();

    $largeFleet = cpqFleet(8, 'CPL');
    $large = cpqQueryCount($largeFleet);

    expect($large)->toBe($small);
});

it('returns exactly the assessment of each pair evaluated on its own', function () {
    $reservation = cpqFleet(6, 'CPE');
    $service = app(DispatchSuitabilityService::class);
    $result = $service->comparePairs($reservation->fresh());

    expect($result['candidates'])->toHaveCount(36);

    foreach ($result['candidates'] as $candidate) {
        $alone = $service->assessPair(
            $reservation->fresh(),
            Vehicle::query()->findOrFail($candidate['vehicle_id']),
            Driver::query()->findOrFail($candidate['driver_id']),
            false,
        );

        expect(collect($candidate)->except('selected')->all())->toEqual(collect($alone)->except('selected')->all());
    }

    $selectable = collect($result['candidates'])->where('pair_selectable', true);
    expect($selectable)->not->toBeEmpty()
        ->and($selectable->count())->toBeLessThan(36)
        ->and(collect($result['candidates'])->pluck('maintenance_plan.state')->unique()->count())->toBeGreaterThan(1);
});
