<?php

use App\Models\AuditLog;
use App\Models\ChargingLog;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\TripLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\EnergyAnalyticsService;
use App\Services\FuelEfficiencyService;
use App\Services\VehicleOdometerService;
use App\Support\FinanceExpensePayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
});

function p5Vehicle(array $attributes = []): Vehicle
{
    return Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('P5-####'),
        'vehicle_type' => 'Service Vehicle',
        'vehicle_condition' => 'brand_new',
        'acquisition_date' => '2026-09-01',
        'department' => 'Logistics',
        'brand' => 'Phase',
        'model' => 'Five',
        'capacity' => 4,
        'powertrain_type' => 'diesel',
        'fuel_type' => 'Diesel',
        'tank_capacity' => 100,
        'current_fuel' => 10,
        'current_odometer' => 1000,
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $attributes));
}

function p5Driver(array $attributes = []): Driver
{
    return Driver::query()->create(array_merge([
        'first_name' => 'Phase',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P5-LIC-####'),
        'license_class' => 'Professional',
        'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09170000000',
        'status' => 'Available',
    ], $attributes));
}

function p5FuelLog(Vehicle $vehicle, float $liters, ?float $odometer, ?string $fillType, string $date, array $attributes = []): FuelLog
{
    static $sequence = 0;
    $sequence++;

    return FuelLog::query()->create(array_merge([
        'fuel_number' => sprintf('P5-FUEL-%05d', $sequence),
        'vehicle_id' => $vehicle->id,
        'driver_id' => p5Driver()->id,
        'fuel_amount' => $liters,
        'fill_type' => $fillType,
        'cost_per_liter' => 60,
        'cost' => $liters * 60,
        'odometer' => $odometer,
        'date' => $date,
        'refuel_time' => sprintf('%02d:00:00', $sequence % 24),
        'fuel_type' => $vehicle->fuel_type === 'Electric' ? 'Gasoline' : $vehicle->fuel_type,
    ], $attributes));
}

/** @return array<string, mixed> */
function p5FuelPayload(Vehicle $vehicle, array $overrides = []): array
{
    return array_merge([
        'vehicle_id' => $vehicle->id,
        'driver_id' => p5Driver()->id,
        'fuel_type' => 'Diesel',
        'fuel_amount' => 20,
        'cost_per_liter' => 61.45,
        'odometer' => 1200,
        'date' => '2026-12-11',
        'refuel_time' => '08:30',
    ], $overrides);
}

function p5Manager(string $role = 'maintenance'): User
{
    return User::factory()->create(['role' => $role]);
}

/** @return array{driverUser: User, dispatch: Dispatch} */
function p5CompletedDispatch(Vehicle $vehicle): array
{
    $driverUser = User::factory()->create(['role' => 'driver']);
    $driver = p5Driver(['user_id' => $driverUser->id]);
    $reservation = Reservation::query()->create([
        'reservation_number' => fake()->unique()->bothify('P5-RSV-####'),
        'patient_name' => 'Phase Five Patient',
        'request_type' => 'Patient Transport',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'pickup_location' => 'Ward A',
        'destination' => 'Clinic',
        'schedule_date' => now()->toDateString(),
        'schedule_time' => '07:00:00',
        'priority' => 'Normal',
        'status' => 'Completed',
    ]);
    $dispatch = Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('P5-DSP-####'),
        'reservation_id' => $reservation->id,
        'dispatch_date' => now()->toDateString(),
        'departure_time' => '07:00:00',
        'trip_status' => 'Completed',
        'completed_at' => now()->subHour(),
    ]);

    return ['driverUser' => $driverUser, 'dispatch' => $dispatch];
}

/** @return array<string, mixed> */
function p5TripPayload(float $start, float $end, float $distance): array
{
    return [
        'start_odometer' => $start,
        'end_odometer' => $end,
        'distance' => $distance,
        'fuel_used' => 2,
        'logbook_photo' => UploadedFile::fake()->image('logbook.png'),
        'arrival_proof_photo' => UploadedFile::fake()->image('arrival.png'),
    ];
}

/** @return array<string, mixed> */
function p5VehiclePayload(array $overrides = []): array
{
    return array_merge([
        'plate_number' => fake()->unique()->bothify('P5N-####'),
        'vehicle_type' => 'Service Vehicle',
        'vehicle_condition' => 'brand_new',
        'acquisition_date' => '2026-09-01',
        'department' => 'Logistics',
        'brand' => 'Toyota',
        'model' => 'HiAce',
        'capacity' => 12,
        'powertrain_type' => 'diesel',
        'fuel_type' => 'Diesel',
        'tank_capacity' => 70,
        'current_fuel' => 40,
        'current_odometer' => 25,
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $overrides);
}

/** @return array<string, mixed> */
function p5VehicleUpdate(Vehicle $vehicle, array $overrides = []): array
{
    return array_merge([
        'plate_number' => $vehicle->plate_number,
        'vehicle_type' => $vehicle->vehicle_type,
        'vehicle_condition' => $vehicle->vehicle_condition,
        'acquisition_date' => $vehicle->acquisition_date?->format('Y-m-d'),
        'department' => $vehicle->department,
        'brand' => $vehicle->brand,
        'model' => $vehicle->model,
        'capacity' => $vehicle->capacity,
        'powertrain_type' => $vehicle->powertrain_type,
        'fuel_type' => $vehicle->fuel_type,
        'tank_capacity' => $vehicle->tank_capacity,
        'status' => $vehicle->status,
        'readiness_status' => $vehicle->readiness_status,
    ], $overrides);
}

function p5WorkOrder(Vehicle $vehicle, array $attributes = []): Maintenance
{
    return Maintenance::query()->create(array_merge([
        'maintenance_number' => fake()->unique()->bothify('P5-MNT-####'),
        'vehicle_id' => $vehicle->id,
        'request_type' => 'Normal',
        'maintenance_type' => 'Preventive Maintenance',
        'description' => 'Scheduled service',
        'maintenance_date' => '2026-12-11',
        'technician' => "P5 Technician \u{2014} Technician \u{2014} In-house",
        'priority' => 'Normal',
        'cost' => 100,
        'status' => 'In Progress',
    ], $attributes));
}

/*
|--------------------------------------------------------------------------
| Odometer integrity and source of truth
|--------------------------------------------------------------------------
*/
it('distinguishes a verified zero, an unknown reading and an unconfirmed legacy zero', function () {
    $this->actingAs(p5Manager('fleet_manager'));

    $this->postJson(route('vehicles.store'), [...p5VehiclePayload(), 'current_odometer' => null, 'odometer_unknown' => true])
        ->assertSuccessful();
    $unknown = Vehicle::query()->latest('id')->first();

    $this->postJson(route('vehicles.store'), [...p5VehiclePayload(), 'current_odometer' => 0])->assertSuccessful();
    $verifiedZero = Vehicle::query()->latest('id')->first();

    $legacyZero = p5Vehicle(['current_odometer' => 0]);
    $legacyPositive = p5Vehicle(['current_odometer' => 2500]);
    $service = app(VehicleOdometerService::class);

    expect($service->state($unknown))->toMatchArray(['state' => 'unknown', 'reading_km' => null])
        ->and($service->state($verifiedZero))->toMatchArray(['state' => 'verified_zero', 'reading_km' => 0.0, 'source' => 'vehicle_record'])
        ->and($service->state($legacyZero))->toMatchArray(['state' => 'unconfirmed', 'reading_km' => null])
        ->and($service->state($legacyPositive))->toMatchArray(['state' => 'legacy_recorded', 'reading_km' => 2500.0])
        ->and($legacyZero->fresh()->odometer_status)->toBeNull()
        ->and($legacyZero->reliableOdometer())->toBeNull();
});

it('rejects an unknown odometer flag combined with a reading and requires one or the other', function () {
    $this->actingAs(p5Manager('fleet_manager'));

    $this->postJson(route('vehicles.store'), [...p5VehiclePayload(), 'current_odometer' => 50, 'odometer_unknown' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('current_odometer');
    $this->postJson(route('vehicles.store'), [...p5VehiclePayload(), 'current_odometer' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('current_odometer');
});

it('rejects invalid odometer formats on fuel transactions without partial writes', function (mixed $odometer) {
    $vehicle = p5Vehicle();

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle, ['odometer' => $odometer]))
        ->assertUnprocessable()->assertJsonValidationErrors('odometer');

    expect(FuelLog::query()->count())->toBe(0)
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(1000.0);
})->with([
    'negative' => [-1],
    'three decimals' => ['1200.123'],
    'above the maximum' => [10000000],
    'text' => ['abc'],
]);

it('blocks an authorized vehicle edit from rolling the odometer back and audits a forward change', function () {
    $vehicle = p5Vehicle();
    $this->actingAs(p5Manager('fleet_manager'));

    $this->putJson(route('vehicles.update', $vehicle), p5VehicleUpdate($vehicle, ['current_odometer' => 900]))
        ->assertUnprocessable()->assertJsonValidationErrors('current_odometer');
    expect((float) $vehicle->fresh()->current_odometer)->toBe(1000.0);

    $this->putJson(route('vehicles.update', $vehicle), p5VehicleUpdate($vehicle, ['current_odometer' => 1500]))->assertOk();

    $audit = AuditLog::query()->where('action', 'Odometer Updated')->sole();
    expect((float) $vehicle->fresh()->current_odometer)->toBe(1500.0)
        ->and($vehicle->fresh()->odometer_source)->toBe('vehicle_update')
        ->and((float) $audit->old_values['current_odometer'])->toBe(1000.0)
        ->and((float) $audit->new_values['current_odometer'])->toBe(1500.0);
});

it('rejects a fuel reading below the current odometer and records nothing', function () {
    $vehicle = p5Vehicle();

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle, ['odometer' => 950]))
        ->assertUnprocessable();

    expect(FuelLog::query()->count())->toBe(0)
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(1000.0)
        ->and((float) $vehicle->fresh()->current_fuel)->toBe(10.0);
});

it('keeps a lower backdated reading as history without lowering the current odometer', function () {
    $vehicle = p5Vehicle(['current_odometer' => 5000, 'odometer_status' => 'confirmed', 'odometer_source' => 'fuel_log', 'odometer_recorded_at' => CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Manila')]);

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle, ['odometer' => 4800, 'date' => '2026-12-05']))
        ->assertCreated();
    expect((float) $vehicle->fresh()->current_odometer)->toBe(5000.0)
        ->and((float) FuelLog::query()->sole()->odometer)->toBe(4800.0);

    $this->postJson(route('fuel.store'), p5FuelPayload($vehicle, ['odometer' => 5200, 'date' => '2026-12-05']))
        ->assertUnprocessable();
    expect((float) $vehicle->fresh()->current_odometer)->toBe(5000.0)
        ->and(FuelLog::query()->count())->toBe(1);
});

it('advances the odometer from charging with provenance', function () {
    $vehicle = p5Vehicle(['powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'tank_capacity' => null, 'current_fuel' => 0, 'battery_capacity_kwh' => 60, 'battery_level_percent' => 20]);

    $this->actingAs(p5Manager())->postJson(route('charging.store'), [
        'vehicle_id' => $vehicle->id,
        'charging_date' => '2026-12-11',
        'charging_time' => '08:00',
        'battery_before_percent' => 20,
        'battery_after_percent' => 80,
        'energy_added_kwh' => 36,
        'charging_cost' => 540,
        'charging_location' => 'Hospital Motor Pool',
        'odometer' => 1100,
    ])->assertCreated();

    expect((float) $vehicle->fresh()->current_odometer)->toBe(1100.0)
        ->and($vehicle->fresh()->odometer_source)->toBe('charging_log')
        ->and($vehicle->fresh()->odometer_status)->toBe('confirmed');
});

it('rejects zero-energy charging records', function () {
    $vehicle = p5Vehicle(['powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'tank_capacity' => null, 'battery_capacity_kwh' => 60, 'battery_level_percent' => 20]);

    $this->actingAs(p5Manager())->postJson(route('charging.store'), [
        'vehicle_id' => $vehicle->id,
        'charging_date' => '2026-12-11',
        'battery_before_percent' => 20,
        'battery_after_percent' => 20,
        'energy_added_kwh' => 0,
        'charging_cost' => 0,
    ])->assertUnprocessable()->assertJsonValidationErrors('energy_added_kwh');

    expect(ChargingLog::query()->count())->toBe(0);
});

it('requires trip distance to equal end minus start and syncs the vehicle odometer from the trip log', function () {
    Storage::fake('local');
    Storage::fake('public');
    config(['filesystems.private_trip_proofs' => 'local']);
    $vehicle = p5Vehicle();
    ['driverUser' => $driverUser, 'dispatch' => $dispatch] = p5CompletedDispatch($vehicle);
    $url = route('trip-logs.store', $dispatch);

    $this->actingAs($driverUser)->post($url, p5TripPayload(1000, 1040, 25), ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('distance');
    expect(TripLog::query()->count())->toBe(0)
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(1000.0);

    $this->post($url, p5TripPayload(1000, 1040, 40), ['Accept' => 'application/json'])->assertSuccessful();

    expect((float) $vehicle->fresh()->current_odometer)->toBe(1040.0)
        ->and($vehicle->fresh()->odometer_source)->toBe('trip_log');
});

it('advances the odometer from a post-trip checklist when no trip log exists', function () {
    $vehicle = p5Vehicle(['current_odometer' => 100]);
    ['driverUser' => $driverUser, 'dispatch' => $dispatch] = p5CompletedDispatch($vehicle);

    $this->actingAs($driverUser)->postJson(route('dispatch.post-trip.store'), [
        'dispatch_id' => $dispatch->id,
        'final_odometer' => 150,
    ])->assertCreated();

    expect((float) $vehicle->fresh()->current_odometer)->toBe(150.0)
        ->and($vehicle->fresh()->odometer_source)->toBe('post_trip_checklist');
});

it('raises the current odometer when a completed service reading exceeds it', function () {
    $vehicle = p5Vehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'current_odometer' => 6000]);
    $maintenance = p5WorkOrder($vehicle, ['odometer' => 6250]);

    $this->actingAs(p5Manager())->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])->assertOk();

    expect((float) $vehicle->fresh()->current_odometer)->toBe(6250.0)
        ->and($vehicle->fresh()->odometer_source)->toBe('maintenance_completion')
        ->and($vehicle->fresh()->status)->toBe('Available');
});

it('does not lower the current odometer when an older service reading is completed', function () {
    $vehicle = p5Vehicle(['status' => 'Maintenance', 'readiness_status' => 'maintenance', 'current_odometer' => 7000]);
    $maintenance = p5WorkOrder($vehicle, ['odometer' => 6500]);

    $this->actingAs(p5Manager())->postJson(route('maintenance.transition', $maintenance), ['status' => 'Completed'])->assertOk();

    expect((float) $vehicle->fresh()->current_odometer)->toBe(7000.0)
        ->and($maintenance->fresh()->status)->toBe('Completed');
});

/*
|--------------------------------------------------------------------------
| Fuel transaction validation
|--------------------------------------------------------------------------
*/
it('rejects a fuel type from another engine family even for administrators', function (string $vehicleFuel, string $powertrain, string $submitted) {
    $vehicle = p5Vehicle(['fuel_type' => $vehicleFuel, 'powertrain_type' => $powertrain]);

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle, ['fuel_type' => $submitted]))
        ->assertUnprocessable();

    expect(FuelLog::query()->count())->toBe(0);
})->with([
    'gasoline into diesel' => ['Diesel', 'diesel', 'Gasoline'],
    'premium into diesel' => ['Diesel', 'diesel', 'Premium Gasoline'],
    'diesel into gasoline' => ['Gasoline', 'gasoline', 'Diesel'],
    'diesel into gasoline hybrid' => ['Gasoline', 'hybrid', 'Diesel'],
    'diesel into gasoline plug-in hybrid' => ['Gasoline', 'plug_in_hybrid', 'Diesel'],
]);

it('accepts gasoline grades for a gasoline vehicle', function () {
    $vehicle = p5Vehicle(['fuel_type' => 'Gasoline', 'powertrain_type' => 'gasoline']);

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle, ['fuel_type' => 'Premium Gasoline']))
        ->assertCreated();
});

it('blocks liquid fuel for battery-electric vehicles', function () {
    $vehicle = p5Vehicle(['powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'tank_capacity' => null, 'current_fuel' => 0, 'battery_capacity_kwh' => 60]);

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle))->assertUnprocessable();

    expect(FuelLog::query()->count())->toBe(0);
});

it('rejects future dates, non-positive quantities and over-precise amounts', function (array $changes, string $field) {
    $vehicle = p5Vehicle();

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle, $changes))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'future date' => [['date' => '2026-12-12'], 'date'],
    'zero litres' => [['fuel_amount' => 0], 'fuel_amount'],
    'three-decimal litres' => [['fuel_amount' => '10.125'], 'fuel_amount'],
    'zero unit price' => [['cost_per_liter' => 0], 'cost_per_liter'],
    'unknown fill type' => [['fill_type' => 'half'], 'fill_type'],
]);

it('computes the authoritative total with decimal arithmetic', function () {
    $vehicle = p5Vehicle();

    $this->actingAs(p5Manager())->postJson(route('fuel.store'), p5FuelPayload($vehicle, ['fuel_amount' => '33.33', 'cost_per_liter' => '61.45', 'fill_type' => 'full']))
        ->assertCreated()->assertJsonPath('fuelLog.cost', '2048.13');

    expect(FuelLog::calculateCost('1.15', '1.15'))->toBe('1.32')
        ->and(FuelLog::calculateCost('0.01', '0.50'))->toBe('0.01')
        ->and(FuelLog::calculateCost(1.005, '1'))->toBe('1.01')
        ->and(FuelLog::query()->sole()->fill_type)->toBe('full');
});

it('leaves fill type immutable on edit and outside the Finance source digest', function () {
    $vehicle = p5Vehicle();
    $fuelLog = p5FuelLog($vehicle, 10, 1100, null, '2026-12-10');

    $this->actingAs(p5Manager())->putJson(route('fuel.update', $fuelLog), [
        'date' => '2026-12-10',
        'refuel_time' => '10:00',
        'cost_per_liter' => 60,
        'fill_type' => 'full',
        'odometer' => 9999,
    ])->assertSuccessful();

    $fuelLog->refresh();
    $digestBefore = FinanceExpensePayload::sourceDigest($fuelLog);
    expect($fuelLog->fill_type)->toBeNull()
        ->and((float) $fuelLog->odometer)->toBe(1100.0);

    $fuelLog->forceFill(['fill_type' => 'partial'])->save();

    expect(FinanceExpensePayload::sourceDigest($fuelLog->fresh()))->toBe($digestBefore);
});

/*
|--------------------------------------------------------------------------
| Fuel consumption and efficiency
|--------------------------------------------------------------------------
*/
it('measures full-to-full consumption including intervening partial fills', function () {
    $vehicle = p5Vehicle();
    $first = p5FuelLog($vehicle, 40, 1000, 'full', '2026-12-01');
    $partial = p5FuelLog($vehicle, 10, 1200, 'partial', '2026-12-03');
    $closing = p5FuelLog($vehicle, 30, 1500, 'full', '2026-12-06');

    $logs = app(FuelEfficiencyService::class)->analyze(FuelLog::query()->get())['fuelLogs']->keyBy('id');

    expect($logs[$closing->id]->measured_full_to_full_km_per_liter)->toBe(12.5)
        ->and($logs[$closing->id]->measured_full_to_full_l_per_100km)->toBe(8.0)
        ->and($logs[$closing->id]->measured_interval_distance_km)->toBe(500.0)
        ->and((float) $logs[$closing->id]->measured_interval_liters)->toBe(40.0)
        ->and($logs[$closing->id]->measured_interval_fill_count)->toBe(2)
        ->and($logs[$partial->id]->estimated_fuel_efficiency_km_per_liter)->toBeNull()
        ->and($logs[$partial->id]->fuel_efficiency_reason)->toContain('Partial fill')
        ->and($logs[$first->id]->measured_full_to_full_km_per_liter)->toBeNull();
});

it('voids a measured interval with an unrecorded intervening fill and keeps legacy estimates labelled', function () {
    $vehicle = p5Vehicle();
    p5FuelLog($vehicle, 40, 1000, 'full', '2026-12-01');
    $legacy = p5FuelLog($vehicle, 10, 1200, null, '2026-12-03');
    $closing = p5FuelLog($vehicle, 30, 1500, 'full', '2026-12-06');

    $result = app(FuelEfficiencyService::class)->analyze(FuelLog::query()->get());
    $logs = $result['fuelLogs']->keyBy('id');

    expect($logs[$closing->id]->measured_full_to_full_km_per_liter)->toBeNull()
        ->and($logs[$closing->id]->measured_efficiency_reason)->toBe('An intervening fill has no recorded fill state.')
        ->and($logs[$legacy->id]->estimated_fuel_efficiency_km_per_liter)->toBe(20.0)
        ->and($logs[$legacy->id]->estimated_fuel_consumption_l_per_100km)->toBe(5.0)
        ->and($result['summary']['aggregate_measured_km_per_liter'])->toBeNull()
        ->and($result['summary']['measured_full_to_full_interval_count'])->toBe(0);
});

it('never produces infinite or negative efficiency', function () {
    $vehicle = p5Vehicle();
    p5FuelLog($vehicle, 40, 1000, 'full', '2026-12-01');
    $same = p5FuelLog($vehicle, 30, 1000, 'full', '2026-12-02');

    $logs = app(FuelEfficiencyService::class)->analyze(FuelLog::query()->get())['fuelLogs']->keyBy('id');

    expect($logs[$same->id]->measured_full_to_full_km_per_liter)->toBeNull()
        ->and($logs[$same->id]->measured_efficiency_reason)->toBe('No positive distance between the full-tank fills.')
        ->and($logs[$same->id]->estimated_fuel_efficiency_km_per_liter)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| EV and hybrid analytics
|--------------------------------------------------------------------------
*/
it('reports BEV kWh metrics as estimates and never derives PHEV km per kWh', function () {
    $bev = p5Vehicle(['powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'tank_capacity' => null, 'current_fuel' => 0, 'battery_capacity_kwh' => 60]);
    $phev = p5Vehicle(['powertrain_type' => 'plug_in_hybrid', 'fuel_type' => 'Gasoline', 'battery_capacity_kwh' => 12]);
    foreach ([[$bev, 120, 24, 360], [$phev, 100, 10, 150]] as [$vehicle, $distance, $kwh, $cost]) {
        ['dispatch' => $dispatch] = p5CompletedDispatch($vehicle);
        TripLog::query()->create(['dispatch_id' => $dispatch->id, 'start_odometer' => 1000, 'end_odometer' => 1000 + $distance, 'distance' => $distance, 'fuel_used' => 0, 'submitted_at' => now()]);
        ChargingLog::query()->create(['charging_location' => 'Hospital Motor Pool', 'vehicle_id' => $vehicle->id, 'charging_date' => now()->toDateString(), 'battery_before_percent' => 20, 'battery_after_percent' => 80, 'energy_added_kwh' => $kwh, 'charging_cost' => $cost]);
    }

    $rows = collect(app(EnergyAnalyticsService::class)->analyze(['start_date' => '2026-12-01', 'end_date' => '2026-12-11'])['vehicles'])->keyBy('vehicle_id');

    expect($rows[$bev->id]['electric_efficiency_km_per_kwh'])->toBe(5.0)
        ->and($rows[$bev->id]['estimated_kwh_per_100km'])->toBe(20.0)
        ->and($rows[$bev->id]['charging_cost_per_kwh'])->toBe(15.0)
        ->and($rows[$bev->id]['electric_efficiency_basis'])->toContain('not measured battery consumption')
        ->and($rows[$phev->id]['electric_efficiency_km_per_kwh'])->toBeNull()
        ->and($rows[$phev->id]['estimated_kwh_per_100km'])->toBeNull()
        ->and($rows[$phev->id]['charging_cost_per_kwh'])->toBe(15.0)
        ->and($rows[$phev->id]['electricity_kwh'])->toBe(10.0)
        ->and($rows[$phev->id]['fuel_liters'])->toBe(0.0);
});
