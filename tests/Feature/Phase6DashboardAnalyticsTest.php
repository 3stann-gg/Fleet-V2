<?php

use App\Models\ChargingLog;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| Phase 6 — dashboard analytics
|--------------------------------------------------------------------------
| "Today" is 2026-12-11 10:00 Asia/Manila. All records are synthetic.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00', 'Asia/Manila'));
    Http::preventStrayRequests();
});

function p6dUser(string $role, array $attributes = []): User
{
    return User::factory()->create(array_merge(['role' => $role, 'status' => 'active'], $attributes));
}

function p6dVehicle(array $attributes = []): Vehicle
{
    static $sequence = 0;
    $sequence++;

    return Vehicle::query()->create(array_merge([
        'plate_number' => sprintf('P6D-%04d', $sequence),
        'vehicle_type' => 'Service Vehicle',
        'brand' => 'Synthetic',
        'model' => 'Analytics',
        'capacity' => 4,
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $attributes));
}

function p6dDriver(array $attributes = []): Driver
{
    static $sequence = 0;
    $sequence++;

    return Driver::query()->create(array_merge([
        'first_name' => 'Synthetic',
        'last_name' => 'Driver'.$sequence,
        'license_number' => sprintf('P6D-DL-%05d', $sequence),
        'license_class' => 'Professional',
        'license_expiry' => '2028-01-01',
        'contact_number' => sprintf('0917%07d', $sequence),
        'status' => 'Available',
    ], $attributes));
}

function p6dReservation(string $createdAt, array $attributes = []): Reservation
{
    static $sequence = 0;
    $sequence++;

    $reservation = Reservation::query()->create(array_merge([
        'reservation_number' => sprintf('P6D-RSV-%05d', $sequence),
        'request_type' => 'staff_transport',
        'pickup_location' => 'Synthetic Wing A',
        'destination' => 'Synthetic Wing B',
        'schedule_date' => '2026-12-20',
        'schedule_time' => '09:00',
        'priority' => 'routine',
        'status' => 'Pending',
    ], $attributes));
    DB::table('reservations')->where('id', $reservation->id)->update(['created_at' => $createdAt]);

    return $reservation->fresh();
}

function p6dDispatch(Reservation $reservation, string $dispatchDate, string $status, ?string $completedAt = null, array $attributes = []): Dispatch
{
    static $sequence = 0;
    $sequence++;

    return Dispatch::query()->create(array_merge([
        'dispatch_number' => sprintf('P6D-DSP-%05d', $sequence),
        'reservation_id' => $reservation->id,
        'dispatch_date' => $dispatchDate,
        'departure_time' => '09:00',
        'trip_status' => $status,
        'completed_at' => $completedAt,
    ], $attributes));
}

function p6dPlan(Vehicle $vehicle, array $attributes = []): VehicleMaintenancePlan
{
    return VehicleMaintenancePlan::query()->create(array_merge([
        'vehicle_id' => $vehicle->id,
        'plan_type' => 'periodic',
        'status' => 'active',
        'vehicle_condition' => $vehicle->vehicle_condition,
        'time_interval_value' => 6,
        'time_interval_unit' => 'months',
        'mileage_interval_km' => 5000,
        'basis_source' => 'authorized_personnel',
        'basis_reference' => 'Synthetic assessment',
        'anchor_date' => '2026-09-01',
        'anchor_odometer' => 1000,
    ], $attributes));
}

function p6dMaintenance(Vehicle $vehicle, string $status, ?string $completionDate = null, array $attributes = []): Maintenance
{
    static $sequence = 0;
    $sequence++;

    return Maintenance::query()->create(array_merge([
        'maintenance_number' => sprintf('P6D-MNT-%05d', $sequence),
        'vehicle_id' => $vehicle->id,
        'maintenance_type' => 'Preventive',
        'description' => 'Synthetic work order',
        'maintenance_date' => '2026-11-20',
        'next_schedule' => '2027-05-20',
        'cost' => 0,
        'status' => $status,
        'completion_date' => $completionDate,
    ], $attributes));
}

function p6dFuel(Vehicle $vehicle, float $liters, float $price, string $date): FuelLog
{
    static $sequence = 0;
    $sequence++;

    return FuelLog::query()->create([
        'fuel_number' => sprintf('P6D-FUEL-%05d', $sequence),
        'vehicle_id' => $vehicle->id,
        'driver_id' => p6dDriver()->id,
        'fuel_amount' => $liters,
        'fill_type' => 'full',
        'cost_per_liter' => $price,
        'cost' => round($liters * $price, 2),
        'odometer' => null,
        'date' => $date,
        'refuel_time' => '08:00:00',
        'fuel_type' => $vehicle->fuel_type,
    ]);
}

/** @return array<string, mixed> */
function p6dAnalytics(User $user, array $query = []): array
{
    return test()->actingAs($user)
        ->getJson(route('dashboard.analytics', $query))
        ->assertOk()
        ->json();
}

/** @param  list<array{key: ?string, count: int}>  $rows */
function p6dCounts(array $rows): array
{
    return collect($rows)->mapWithKeys(fn (array $row): array => [$row['key'] ?? 'null' => $row['count']])->all();
}

/*
|--------------------------------------------------------------------------
| Period selection
|--------------------------------------------------------------------------
*/

it('defaults to the last 30 Manila calendar days inclusive of today', function (): void {
    $period = p6dAnalytics(p6dUser('fleet_manager'))['period'];

    expect($period)->toMatchArray([
        'preset' => '30d',
        'start_date' => '2026-11-12',
        'end_date' => '2026-12-11',
        'days' => 30,
        'granularity' => 'day',
        'timezone' => 'Asia/Manila',
    ]);
});

it('resolves every preset to inclusive Manila boundaries and a bucket size', function (string $preset, string $start, int $days, string $granularity): void {
    $period = p6dAnalytics(p6dUser('fleet_manager'), ['preset' => $preset])['period'];

    expect($period['start_date'])->toBe($start)
        ->and($period['end_date'])->toBe('2026-12-11')
        ->and($period['days'])->toBe($days)
        ->and($period['granularity'])->toBe($granularity);
})->with([
    'last 7 days' => ['7d', '2026-12-05', 7, 'day'],
    'last 30 days' => ['30d', '2026-11-12', 30, 'day'],
    'last 90 days' => ['90d', '2026-09-13', 90, 'week'],
    'current month' => ['month', '2026-12-01', 11, 'day'],
]);

it('keeps the Manila date until Manila midnight', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 23:30:00', 'Asia/Manila'));

    expect(p6dAnalytics(p6dUser('fleet_manager'), ['preset' => '7d'])['period']['end_date'])->toBe('2026-12-11');
});

it('uses the Manila date, not the UTC date, just after Manila midnight', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 16:30:00', 'UTC'));

    expect(p6dAnalytics(p6dUser('fleet_manager'), ['preset' => '7d'])['period'])->toMatchArray(['start_date' => '2026-12-06', 'end_date' => '2026-12-12']);
});

it('accepts a custom range up to the maximum length and buckets long ranges by month', function (): void {
    $user = p6dUser('fleet_manager');
    $maximum = p6dAnalytics($user, ['preset' => 'custom', 'start_date' => '2025-12-11', 'end_date' => '2026-12-11']);

    expect($maximum['period']['days'])->toBe(366)
        ->and($maximum['period']['granularity'])->toBe('month')
        ->and(collect($maximum['sections']['operations']['dispatches']['trend'])->pluck('bucket')->all())
        ->toBe(['2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12']);
});

it('rejects invalid period selections', function (array $query, string $field): void {
    $this->actingAs(p6dUser('fleet_manager'))
        ->getJson(route('dashboard.analytics', $query))
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'reversed range' => [['preset' => 'custom', 'start_date' => '2026-12-10', 'end_date' => '2026-12-01'], 'end_date'],
    'range over the maximum' => [['preset' => 'custom', 'start_date' => '2025-12-10', 'end_date' => '2026-12-11'], 'end_date'],
    'future end date' => [['preset' => 'custom', 'start_date' => '2026-12-01', 'end_date' => '2026-12-12'], 'end_date'],
    'malformed start date' => [['preset' => 'custom', 'start_date' => '12/01/2026', 'end_date' => '2026-12-11'], 'start_date'],
    'missing custom dates' => [['preset' => 'custom'], 'start_date'],
    'unknown preset' => [['preset' => 'year'], 'preset'],
]);

it('ignores custom dates when a preset is selected', function (): void {
    $period = p6dAnalytics(p6dUser('fleet_manager'), ['preset' => '7d', 'start_date' => 'bad', 'end_date' => 'bad'])['period'];

    expect($period['start_date'])->toBe('2026-12-05');
});

/*
|--------------------------------------------------------------------------
| Vehicles and drivers (current snapshot)
|--------------------------------------------------------------------------
*/

it('counts current vehicles once each by status, type and powertrain, excluding archived vehicles', function (): void {
    $manager = p6dUser('fleet_manager');
    p6dVehicle(['status' => 'Available', 'vehicle_type' => 'Service Vehicle']);
    p6dVehicle(['status' => 'On Trip', 'readiness_status' => 'in_use', 'vehicle_type' => 'Ambulance', 'powertrain_type' => 'diesel', 'fuel_type' => 'Diesel']);
    p6dVehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'vehicle_type' => 'SUV', 'powertrain_type' => 'electric', 'fuel_type' => 'Electric']);
    p6dVehicle(['status' => 'Out of Service', 'readiness_status' => 'unavailable', 'vehicle_type' => 'Motorcycle']);
    p6dVehicle(['status' => 'Available', 'vehicle_type' => 'Ambulance', 'archived_at' => now(), 'archived_by' => $manager->id]);

    $fleet = p6dAnalytics($manager)['sections']['fleet'];

    expect($fleet['kind'])->toBe('current')
        ->and($fleet['total'])->toBe(4)
        ->and($fleet['ready'])->toBe(1)
        ->and(p6dCounts($fleet['by_status']))->toBe(['Available' => 1, 'On Trip' => 1, 'Maintenance' => 1, 'Out of Service' => 1])
        ->and(p6dCounts($fleet['by_type']))->toBe(['Ambulance' => 1, 'Service Vehicle' => 1, 'SUV' => 1, 'Motorcycle' => 1])
        ->and(p6dCounts($fleet['by_powertrain']))->toBe(['gasoline' => 2, 'diesel' => 1, 'hybrid' => 0, 'plug_in_hybrid' => 0, 'electric' => 1])
        ->and(array_sum(array_column($fleet['by_status'], 'count')))->toBe($fleet['total']);
});

it('defines the driver ratio with a numerator and denominator and counts assigned drivers once', function (): void {
    $manager = p6dUser('fleet_manager');
    p6dVehicle(['status' => 'Available']);
    p6dVehicle(['status' => 'On Trip', 'readiness_status' => 'in_use']);
    p6dVehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance']);
    p6dVehicle(['status' => 'Out of Service', 'readiness_status' => 'unavailable']);
    $busy = p6dDriver(['status' => 'On Duty']);
    $finished = p6dDriver(['status' => 'Available']);
    p6dDriver(['status' => 'Available']);
    p6dDriver(['status' => 'On Leave']);
    p6dDriver(['status' => 'Available', 'archived_at' => now(), 'archived_by' => $manager->id]);
    p6dDispatch(p6dReservation('2026-12-10 08:00:00', ['driver_id' => $busy->id, 'status' => 'Approved']), '2026-12-11', 'En Route');
    p6dDispatch(p6dReservation('2026-12-10 09:00:00', ['driver_id' => $busy->id, 'status' => 'Approved']), '2026-12-11', 'Assigned');
    p6dDispatch(p6dReservation('2026-12-10 10:00:00', ['driver_id' => $finished->id, 'status' => 'Completed']), '2026-12-10', 'Completed', '2026-12-10 12:00:00');

    $drivers = p6dAnalytics($manager)['sections']['drivers'];

    expect($drivers['total'])->toBe(4)
        ->and($drivers['active'])->toBe(3)
        ->and($drivers['assigned_to_ongoing_dispatch'])->toBe(1)
        ->and(p6dCounts($drivers['by_status']))->toBe(['Available' => 2, 'On Duty' => 1, 'On Leave' => 1, 'Inactive' => 0])
        ->and($drivers['ratio'])->toMatchArray(['value' => 1.0, 'numerator' => 3, 'denominator' => 3]);
});

it('reports no driver ratio instead of dividing by zero when no vehicle is active', function (): void {
    p6dDriver(['status' => 'Available']);

    $ratio = p6dAnalytics(p6dUser('dispatcher'))['sections']['drivers']['ratio'];

    expect($ratio)->toMatchArray(['value' => null, 'numerator' => 1, 'denominator' => 0]);
});

/*
|--------------------------------------------------------------------------
| Reservations and dispatch (period)
|--------------------------------------------------------------------------
*/

it('separates reservation creation, scheduling, dispatch and completion dates without double counting', function (): void {
    $manager = p6dUser('fleet_manager');
    $first = p6dReservation('2026-12-05 00:00:00', ['status' => 'Pending', 'schedule_date' => '2026-12-07']);
    $before = p6dReservation('2026-12-04 23:59:59', ['status' => 'Approved']);
    $last = p6dReservation('2026-12-11 23:59:59', ['status' => 'Approved', 'priority' => 'emergency']);
    $rejected = p6dReservation('2026-12-08 09:00:00', ['status' => 'Rejected', 'request_type' => 'patient_transfer']);
    p6dReservation('2026-12-08 12:00:00', ['status' => 'Pending', 'archived_at' => now()]);
    $older = p6dReservation('2026-11-01 08:00:00', ['status' => 'Approved', 'schedule_date' => '2026-11-01']);

    p6dDispatch($first, '2026-12-06', 'Completed', '2026-12-06 15:00:00');
    p6dDispatch($first, '2026-12-05', 'Cancelled');
    p6dDispatch($last, '2026-12-10', 'Completed');
    p6dDispatch($before, '2026-12-01', 'Completed', '2026-12-05 08:00:00');
    p6dDispatch($rejected, '2026-12-07', 'Cancelled', null, ['archived_at' => now()]);
    p6dDispatch($older, '2026-11-01', 'En Route');

    $operations = p6dAnalytics($manager, ['preset' => '7d'])['sections']['operations'];

    expect($operations['current'])->toBe(['kind' => 'current', 'pending_reservations' => 1, 'open_emergency_requests' => 1, 'ongoing_dispatches' => 1])
        ->and($operations['reservations_created']['total'])->toBe(3)
        ->and(p6dCounts($operations['reservations_created']['by_status']))->toBe(['Pending' => 1, 'Approved' => 1, 'Scheduled' => 0, 'Completed' => 0, 'Rejected' => 1, 'Cancelled' => 0])
        ->and(collect($operations['reservations_created']['by_request_type'])->map(fn (array $row): array => [$row['label'], $row['count']])->all())
        ->toBe([['Staff Transport', 2], ['Patient Transfer', 1]])
        ->and($operations['reservations_scheduled']['total'])->toBe(1)
        ->and($operations['dispatches']['total'])->toBe(3)
        ->and(p6dCounts($operations['dispatches']['by_status']))->toMatchArray(['Completed' => 2, 'Cancelled' => 1, 'En Route' => 0])
        ->and($operations['trips_completed']['total'])->toBe(2)
        ->and($operations['trips_completed']['completed_without_timestamp'])->toBe(1)
        ->and($operations['trips_completed']['coverage_note'])->toContain('1 completed dispatch(es)');
});

it('returns a sorted trend bucket for every day, including recorded zeros', function (): void {
    p6dReservation('2026-12-05 08:00:00');
    p6dReservation('2026-12-08 08:00:00');
    p6dReservation('2026-12-08 17:00:00');

    $trend = p6dAnalytics(p6dUser('dispatcher'), ['preset' => '7d'])['sections']['operations']['reservations_created']['trend'];

    expect(collect($trend)->pluck('count', 'bucket')->all())->toBe([
        '2026-12-05' => 1, '2026-12-06' => 0, '2026-12-07' => 0, '2026-12-08' => 2,
        '2026-12-09' => 0, '2026-12-10' => 0, '2026-12-11' => 0,
    ]);
});

it('groups 90-day trends into Monday weeks clipped to the period', function (): void {
    p6dDispatch(p6dReservation('2026-09-13 08:00:00'), '2026-09-13', 'Completed', '2026-09-13 12:00:00');
    p6dDispatch(p6dReservation('2026-09-14 08:00:00'), '2026-09-14', 'Completed', '2026-09-14 12:00:00');

    $trend = p6dAnalytics(p6dUser('fleet_manager'), ['preset' => '90d'])['sections']['operations']['dispatches']['trend'];

    expect($trend[0])->toMatchArray(['bucket' => '2026-09-07', 'start_date' => '2026-09-13', 'end_date' => '2026-09-13', 'count' => 1])
        ->and($trend[1])->toMatchArray(['bucket' => '2026-09-14', 'start_date' => '2026-09-14', 'end_date' => '2026-09-20', 'count' => 1])
        ->and(end($trend)['end_date'])->toBe('2026-12-11')
        ->and(array_sum(array_column($trend, 'count')))->toBe(2);
});

/*
|--------------------------------------------------------------------------
| Maintenance planning (current)
|--------------------------------------------------------------------------
*/

it('reports maintenance plan states from the due calculator without treating an unknown odometer as zero', function (): void {
    $maintenanceUser = p6dUser('maintenance');
    $overdue = p6dVehicle(['vehicle_condition' => 'brand_new', 'acquisition_date' => '2026-08-01', 'current_odometer' => 9000, 'odometer_status' => 'recorded']);
    p6dPlan($overdue);
    $unknown = p6dVehicle(['vehicle_condition' => 'second_hand', 'acquisition_date' => '2026-08-01', 'current_odometer' => 0, 'odometer_status' => 'unknown']);
    p6dPlan($unknown);
    $inspected = p6dVehicle(['vehicle_condition' => 'second_hand', 'acquisition_date' => '2026-08-01', 'maintenance_history_status' => 'partial']);
    p6dMaintenance($inspected, 'Completed', '2026-12-01', ['maintenance_type' => 'Inspection']);
    p6dMaintenance($inspected, 'Completed', '2026-10-01');
    p6dMaintenance($overdue, 'Scheduled');
    p6dVehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance']);
    $archived = p6dVehicle(['vehicle_condition' => 'brand_new', 'archived_at' => now(), 'archived_by' => $maintenanceUser->id]);
    p6dPlan($archived);

    $maintenance = p6dAnalytics($maintenanceUser)['sections']['maintenance'];

    expect($maintenance['kind'])->toBe('current')
        ->and(p6dCounts($maintenance['plans_by_state']))->toBe(['overdue' => 1, 'due' => 0, 'upcoming' => 0, 'unconfirmed' => 1, 'not_yet_due' => 0])
        ->and(p6dCounts($maintenance['vehicles_by_state']))->toBe(['overdue' => 1, 'due' => 0, 'upcoming' => 0, 'unconfirmed' => 1, 'not_yet_due' => 0])
        ->and($maintenance['active_plan_count'])->toBe(2)
        ->and($maintenance['vehicles_with_active_plans'])->toBe(2)
        ->and($maintenance['vehicles_without_active_plan'])->toBe(2)
        ->and($maintenance['brand_new_without_first_service_plan'])->toBe(1)
        ->and($maintenance['second_hand_history_not_recorded'])->toBe(1)
        ->and($maintenance['second_hand_intake_recommended'])->toBe(1)
        ->and($maintenance['vehicles_in_maintenance'])->toBe(1)
        ->and($maintenance['open_work_orders'])->toBe(1)
        ->and($maintenance['work_orders_completed_in_period'])->toMatchArray(['kind' => 'period', 'count' => 1]);
});

it('treats an intake inspection completed on the acquisition date as done', function (): void {
    $vehicle = p6dVehicle(['vehicle_condition' => 'second_hand', 'acquisition_date' => '2026-12-01', 'maintenance_history_status' => 'partial']);
    p6dMaintenance($vehicle, 'Completed', '2026-12-01', ['maintenance_type' => 'Inspection']);
    DB::table('maintenances')->where('vehicle_id', $vehicle->id)->update(['completion_date' => '2026-12-01']);
    DB::table('vehicles')->where('id', $vehicle->id)->update(['acquisition_date' => '2026-12-01 00:00:00']);
    $secondHand = p6dVehicle(['vehicle_condition' => 'second_hand', 'acquisition_date' => '2026-12-01', 'maintenance_history_status' => 'partial']);
    p6dMaintenance($secondHand, 'Completed', '2026-11-30', ['maintenance_type' => 'Inspection']);

    expect(p6dAnalytics(p6dUser('maintenance'))['sections']['maintenance']['second_hand_intake_recommended'])->toBe(1);
});

it('counts plans and vehicles separately when one vehicle has several plans', function (): void {
    $vehicle = p6dVehicle(['vehicle_condition' => 'brand_new', 'current_odometer' => 9000, 'odometer_status' => 'recorded']);
    p6dPlan($vehicle);
    p6dPlan($vehicle, ['plan_type' => 'first_service', 'mileage_interval_km' => 1000, 'anchor_odometer' => 0]);

    $maintenance = p6dAnalytics(p6dUser('fleet_manager'))['sections']['maintenance'];

    expect($maintenance['active_plan_count'])->toBe(2)
        ->and(p6dCounts($maintenance['plans_by_state'])['overdue'])->toBe(2)
        ->and(p6dCounts($maintenance['vehicles_by_state'])['overdue'])->toBe(1)
        ->and($maintenance['brand_new_without_first_service_plan'])->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Registration, insurance and ownership transfer (current)
|--------------------------------------------------------------------------
*/

it('reports registration, insurance and ownership transfer separately without identifiers', function (): void {
    $manager = p6dUser('fleet_manager');
    p6dVehicle(['plate_number' => 'P6D-SECRET-1', 'mv_file_number' => 'MVSECRET123', 'registration_expiry' => '2027-06-01', 'insurance_expiry' => '2026-12-20']);
    p6dVehicle(['registration_expiry' => '2026-12-01', 'insurance_expiry' => null]);
    p6dVehicle(['registration_expiry' => null, 'registration_record_status' => 'pending', 'insurance_expiry' => '2026-01-01']);
    p6dVehicle(['vehicle_condition' => 'second_hand', 'ownership_transfer_status' => 'pending', 'insurance_expiry' => '2027-12-01']);
    p6dVehicle(['registration_expiry' => '2026-01-01', 'archived_at' => now(), 'archived_by' => $manager->id]);

    $response = $this->actingAs($manager)->getJson(route('dashboard.analytics'))->assertOk();
    $compliance = $response->json('sections.compliance');

    expect($compliance['vehicle_count'])->toBe(4)
        ->and(p6dCounts($compliance['registration']))->toBe(['valid' => 1, 'expiring_soon' => 0, 'expired' => 1, 'pending_documentation' => 1, 'not_recorded' => 1])
        ->and(p6dCounts($compliance['insurance']))->toBe(['valid' => 1, 'expiring_soon' => 1, 'expired' => 1, 'not_recorded' => 1])
        ->and($compliance['ownership_transfer'])->toBe(['applicable_vehicles' => 1, 'by_state' => [['label' => 'Transfer pending', 'count' => 1]]]);
    $response->assertDontSee('P6D-SECRET-1')->assertDontSee('MVSECRET123');
});

/*
|--------------------------------------------------------------------------
| Fuel and energy (period, cost-analysis roles only)
|--------------------------------------------------------------------------
*/

it('reports recorded fuel by type and charging energy separately for the period', function (): void {
    $gasoline = p6dVehicle();
    $diesel = p6dVehicle(['powertrain_type' => 'diesel', 'fuel_type' => 'Diesel']);
    $electric = p6dVehicle(['powertrain_type' => 'electric', 'fuel_type' => 'Electric']);
    p6dFuel($gasoline, 20, 60, '2026-12-01');
    p6dFuel($gasoline, 10, 65, '2026-12-05');
    p6dFuel($diesel, 30, 55, '2026-12-03');
    p6dFuel($gasoline, 50, 58, '2026-10-01');
    ChargingLog::query()->create([
        'vehicle_id' => $electric->id,
        'charging_date' => '2026-12-02',
        'battery_before_percent' => 20,
        'battery_after_percent' => 80,
        'energy_added_kwh' => 40,
        'charging_location' => 'Synthetic charger',
        'charging_cost' => 400,
    ]);

    $fuel = p6dAnalytics(p6dUser('fleet_manager'))['sections']['fuel'];
    $types = collect($fuel['fuel_types'])->keyBy('fuel_type');

    expect($fuel['kind'])->toBe('period')
        ->and($types['Gasoline'])->toMatchArray(['record_count' => 2, 'total_liters' => 30.0, 'total_expenditure' => 1850.0, 'latest_price' => 65.0])
        ->and($types['Diesel'])->toMatchArray(['record_count' => 1, 'total_liters' => 30.0, 'total_expenditure' => 1650.0])
        ->and($types['Premium Gasoline']['record_count'])->toBe(0)
        ->and($fuel['fuel'])->toEqual(['total_liters' => 60, 'total_expenditure' => 3500, 'record_count' => 3])
        ->and($fuel['charging'])->toEqual(['total_kwh' => 40, 'total_cost' => 400])
        ->and($fuel['source'])->toContain('not live or national market prices')
        ->and($fuel['efficiency']['measured_km_per_liter'])->toBeNull()
        ->and($fuel['efficiency']['estimated_km_per_liter'])->toBeNull();
});

it('reports an empty fuel period as no records rather than invented values', function (): void {
    p6dFuel(p6dVehicle(), 20, 60, '2026-10-01');

    $fuel = p6dAnalytics(p6dUser('maintenance'), ['preset' => '7d'])['sections']['fuel'];

    expect($fuel['fuel'])->toEqual(['total_liters' => 0, 'total_expenditure' => 0, 'record_count' => 0])
        ->and(collect($fuel['fuel_types'])->every(fn (array $type): bool => $type['record_count'] === 0 && $type['latest_price'] === null))->toBeTrue();
});

it('makes no Finance request and returns no Finance budget figures', function (): void {
    config([
        'services.finance.enabled' => true,
        'services.finance.budget_read_enabled' => true,
        'services.finance.outbound.base_url' => 'https://provider.finance.test',
        'services.finance.outbound.key' => 'synthetic-test-key',
    ]);
    Http::fake();

    $response = $this->actingAs(p6dUser('fleet_manager'))->getJson(route('dashboard.analytics'))->assertOk();

    Http::assertNothingSent();
    expect($response->getContent())->not->toContain('allocated')
        ->not->toContain('remaining')
        ->not->toContain('synthetic-test-key')
        ->and($response->json('links.cost_analysis'))->toBe(route('cost-analysis'));
});

/*
|--------------------------------------------------------------------------
| Authorization, scoping and privacy
|--------------------------------------------------------------------------
*/

it('returns only the sections each role is already authorized to see', function (string $role, array $sections): void {
    $payload = p6dAnalytics(p6dUser($role, ['department' => 'Synthetic Department']));

    expect($payload['visible_sections'])->toBe($sections)
        ->and(array_keys($payload['sections']))->toBe($sections);
})->with([
    'fleet manager' => ['fleet_manager', ['fleet', 'drivers', 'operations', 'maintenance', 'compliance', 'fuel']],
    'it admin' => ['it_admin', ['fleet', 'drivers', 'operations', 'maintenance', 'compliance', 'fuel']],
    'dispatcher' => ['dispatcher', ['fleet', 'drivers', 'operations', 'maintenance', 'compliance']],
    'maintenance' => ['maintenance', ['fleet', 'maintenance', 'compliance', 'fuel']],
    'department head' => ['department_head', ['operations']],
    'driver' => ['driver', ['operations']],
]);

it('only links to modules the user may open', function (): void {
    $links = p6dAnalytics(p6dUser('department_head', ['department' => 'Synthetic Department']))['links'];

    expect($links['cost_analysis'])->toBeNull()
        ->and($links['maintenance'])->toBeNull()
        ->and($links['vehicles'])->toBeNull()
        ->and($links['reservations'])->toBe(route('reservation.index'));
});

it('limits a driver to their own reservations and dispatches', function (): void {
    $driverUser = p6dUser('driver');
    $own = p6dDriver(['user_id' => $driverUser->id]);
    $other = p6dDriver();
    p6dDispatch(p6dReservation('2026-12-09 08:00:00', ['driver_id' => $own->id, 'status' => 'Approved']), '2026-12-10', 'Assigned');
    p6dDispatch(p6dReservation('2026-12-09 09:00:00', ['driver_id' => $other->id, 'status' => 'Approved']), '2026-12-10', 'Assigned');
    p6dReservation('2026-12-09 10:00:00', ['driver_id' => $other->id]);

    $operations = p6dAnalytics($driverUser)['sections']['operations'];

    expect($operations['reservations_created']['total'])->toBe(1)
        ->and($operations['dispatches']['total'])->toBe(1)
        ->and($operations['current']['ongoing_dispatches'])->toBe(1)
        ->and($operations['current']['pending_reservations'])->toBe(0);
});

it('limits a department head to their own department', function (): void {
    $head = p6dUser('department_head', ['department' => 'Radiology']);
    p6dDispatch(p6dReservation('2026-12-09 08:00:00', ['department' => 'Radiology']), '2026-12-10', 'Assigned');
    p6dDispatch(p6dReservation('2026-12-09 09:00:00', ['department' => 'Emergency']), '2026-12-10', 'Assigned');
    p6dReservation('2026-12-09 10:00:00', ['department' => 'Emergency']);

    $operations = p6dAnalytics($head)['sections']['operations'];

    expect($operations['reservations_created']['total'])->toBe(1)
        ->and($operations['dispatches']['total'])->toBe(1);
});

it('returns nothing for a department head with no department', function (): void {
    p6dReservation('2026-12-09 08:00:00', ['department' => 'Radiology']);

    expect(p6dAnalytics(p6dUser('department_head', ['department' => null]))['sections']['operations']['reservations_created']['total'])->toBe(0);
});

it('requires authentication for the analytics endpoint', function (): void {
    $this->getJson(route('dashboard.analytics'))->assertUnauthorized();
});

it('rejects a user whose role has no dashboard module access', function (): void {
    $this->actingAs(p6dUser('unassigned_role'))->getJson(route('dashboard.analytics'))->assertForbidden();
});

it('never exposes patient, contact, licence, plate or location details', function (): void {
    $manager = p6dUser('fleet_manager');
    $vehicle = p6dVehicle(['plate_number' => 'P6D-PLATE-777', 'chassis_number' => 'CHASSIS-SECRET', 'engine_number' => 'ENGINE-SECRET']);
    $driver = p6dDriver(['license_number' => 'P6D-LICENSE-999', 'contact_number' => '09179990000']);
    p6dDispatch(p6dReservation('2026-12-09 08:00:00', [
        'driver_id' => $driver->id,
        'vehicle_id' => $vehicle->id,
        'patient_name' => 'Synthetic Patient Name',
        'contact_number' => '09170001234',
        'pickup_location' => 'Synthetic Pickup Street',
        'destination' => 'Synthetic Destination Street',
        'status' => 'Approved',
    ]), '2026-12-10', 'En Route');

    $content = $this->actingAs($manager)->getJson(route('dashboard.analytics'))->assertOk()->getContent();

    foreach (['P6D-PLATE-777', 'CHASSIS-SECRET', 'ENGINE-SECRET', 'P6D-LICENSE-999', '09179990000', 'Synthetic Patient Name', '09170001234', 'Synthetic Pickup Street', 'Synthetic Destination Street', 'latitude', 'longitude'] as $value) {
        expect($content)->not->toContain($value);
    }
});

it('marks analytics responses as private and not cacheable', function (): void {
    $response = $this->actingAs(p6dUser('fleet_manager'))->getJson(route('dashboard.analytics'))->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

/*
|--------------------------------------------------------------------------
| Performance
|--------------------------------------------------------------------------
*/

it('runs a bounded number of queries regardless of fleet size', function (): void {
    $manager = p6dUser('fleet_manager');
    $seed = function (int $count): void {
        foreach (range(1, $count) as $index) {
            $vehicle = p6dVehicle(['vehicle_condition' => $index % 2 ? 'brand_new' : 'second_hand', 'current_odometer' => 9000, 'odometer_status' => 'recorded', 'registration_expiry' => '2027-01-01']);
            p6dPlan($vehicle);
            p6dFuel($vehicle, 10, 60, '2026-12-01');
            p6dDispatch(p6dReservation('2026-12-01 08:00:00'), '2026-12-01', 'Completed', '2026-12-01 12:00:00');
        }
    };
    $measure = function () use ($manager): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($manager)->getJson(route('dashboard.analytics'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $seed(2);
    $small = $measure();
    $seed(8);
    $large = $measure();

    expect($large)->toBe($small)->and($small)->toBeLessThanOrEqual(50);
});

/*
|--------------------------------------------------------------------------
| Existing dashboard KPI corrections
|--------------------------------------------------------------------------
*/

it('excludes archived vehicles and drivers from the existing dashboard KPIs', function (): void {
    $manager = p6dUser('fleet_manager');
    p6dVehicle();
    p6dVehicle(['archived_at' => now(), 'archived_by' => $manager->id]);
    p6dDriver(['status' => 'On Duty']);
    p6dDriver(['status' => 'On Duty', 'archived_at' => now(), 'archived_by' => $manager->id]);

    $this->actingAs($manager)->getJson(route('dashboard.data'))
        ->assertOk()
        ->assertJsonPath('ready_vehicles', 1)
        ->assertJsonPath('drivers_on_duty', 1);
});

it('reports average fuel level as unknown instead of zero when no vehicle has fuel data', function (): void {
    p6dVehicle(['tank_capacity' => null, 'current_fuel' => 0]);

    $this->actingAs(p6dUser('fleet_manager'))->getJson(route('dashboard.data'))
        ->assertOk()
        ->assertJsonPath('average_fuel_level', null);
});

it('renders the analytics panel and period control on the dashboard page', function (): void {
    $this->actingAs(p6dUser('fleet_manager'))->get(route('dashboard'))
        ->assertOk()
        ->assertSee('id="dashboardAnalytics"', false)
        ->assertSee(route('dashboard.analytics'), false)
        ->assertSee('id="dashboardAnalyticsPeriod"', false)
        ->assertSee('assets/js/dashboard/dashboard-analytics.js', false);
});
