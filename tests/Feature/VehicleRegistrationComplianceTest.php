<?php

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\FleetNotification;
use App\Models\FleetSetting;
use App\Models\Reservation;
use App\Models\RoutePlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DispatchAssignmentService;
use App\Services\DispatchSuitabilityService;
use App\Services\VehicleRegistrationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-22 09:00:00', 'Asia/Manila'));
});

function p4rPayload(array $overrides = []): array
{
    return array_merge([
        'plate_number' => fake()->unique()->bothify('P4R-####'),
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

function p4rVehicle(array $attributes = []): Vehicle
{
    $payload = p4rPayload($attributes);

    return Vehicle::query()->create($payload);
}

/** Minimal fleet manager update payload that keeps the vehicle's current core values. */
function p4rUpdate(Vehicle $vehicle, array $overrides = []): array
{
    return array_merge([
        'plate_number' => $vehicle->plate_number,
        'vehicle_type' => $vehicle->vehicle_type,
        'vehicle_condition' => $vehicle->vehicle_condition,
        'acquisition_date' => $vehicle->acquisition_date?->format('Y-m-d'),
        'department' => $vehicle->department,
        'capacity' => $vehicle->capacity,
        'powertrain_type' => $vehicle->powertrain_type,
        'fuel_type' => $vehicle->fuel_type,
        'tank_capacity' => $vehicle->tank_capacity,
        'status' => $vehicle->status,
        'readiness_status' => $vehicle->readiness_status,
    ], $overrides);
}

function p4rManager(): User
{
    return User::factory()->create(['role' => 'fleet_manager']);
}

function p4rAssess(Vehicle $vehicle): array
{
    return app(VehicleRegistrationService::class)->assess($vehicle->fresh());
}

function p4rDriver(): Driver
{
    $driver = Driver::query()->create([
        'first_name' => 'Phase',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P4R-LIC-####'),
        'license_class' => 'Professional',
        'clutch_authorization' => 'MT',
        'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09170000000',
        'status' => 'Available',
    ]);
    $driver->licenseCodes()->create(['code' => 'B']);

    return $driver;
}

function p4rReservation(array $attributes = []): Reservation
{
    $reservation = Reservation::query()->create(array_merge([
        'reservation_number' => fake()->unique()->bothify('P4R-RSV-####'),
        'patient_name' => 'Phase Four Request',
        'request_type' => 'Administrative Trip',
        'pickup_location' => 'Hospital',
        'destination' => 'Clinic',
        'schedule_date' => now()->addDay()->toDateString(),
        'schedule_time' => '09:00:00',
        'priority' => 'Normal',
        'status' => 'Approved',
    ], $attributes));

    RoutePlan::query()->create([
        'route_number' => fake()->unique()->bothify('P4R-ROUTE-####'),
        'reservation_id' => $reservation->id,
        'origin' => 'Hospital',
        'destination' => 'Clinic',
        'priority' => 'Normal',
        'department' => 'Logistics',
        'status' => 'Ready For Dispatch',
        'departure_date' => now()->addDay()->toDateString(),
        'departure_time' => '09:00:00',
        'estimated_distance_km' => 20,
        'estimated_duration_minutes' => 30,
    ]);

    return $reservation->fresh();
}

function p4rDispatchVehicle(array $attributes = []): Vehicle
{
    return p4rVehicle(array_merge([
        'lto_vehicle_category' => 'M1',
        'capacity' => 4,
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'tank_capacity' => 50,
        'current_fuel' => 30,
        'transmission_type' => 'automatic',
        'insurance_expiry' => now()->addYear()->toDateString(),
    ], $attributes));
}

/*
|--------------------------------------------------------------------------
| Schema and legacy compatibility
|--------------------------------------------------------------------------
*/
it('adds only nullable registration columns and leaves legacy vehicles unconfirmed', function () {
    foreach ([
        'conduction_sticker_number', 'mv_file_number', 'engine_number', 'chassis_number',
        'registration_record_status', 'registration_date', 'certificate_of_registration_number',
        'official_receipt_number', 'registration_reviewed_at', 'registration_reviewed_by',
        'insurance_policy_number', 'ownership_transfer_status', 'ownership_transfer_completed_at',
    ] as $column) {
        expect(Schema::hasColumn('vehicles', $column))->toBeTrue();
    }

    $legacy = p4rVehicle();
    $assessment = p4rAssess($legacy);

    expect($legacy->fresh()->registration_record_status)->toBeNull()
        ->and($assessment['registration']['state'])->toBe('not_recorded')
        ->and($assessment['insurance']['state'])->toBe('not_recorded')
        ->and($assessment['information_gaps'])->toContain('Registration expiry is not recorded; registration validity is unconfirmed.');

    $this->actingAs(p4rManager())
        ->putJson(route('vehicles.update', $legacy), p4rUpdate($legacy, ['department' => 'Emergency']))
        ->assertOk();

    expect($legacy->fresh()->department)->toBe('Emergency');
});

/*
|--------------------------------------------------------------------------
| Registration expiry for every vehicle type
|--------------------------------------------------------------------------
*/
it('accepts registration expiry on creation for every vehicle type', function (string $type, array $extra) {
    $this->actingAs(p4rManager())
        ->postJson(route('vehicles.store'), p4rPayload([
            'vehicle_type' => $type,
            'registration_expiry' => '2027-05-31',
            ...$extra,
        ]))
        ->assertSuccessful();

    expect(Vehicle::query()->where('vehicle_type', $type)->value('registration_expiry')?->toDateString())->toBe('2027-05-31');
})->with([
    'ambulance' => ['Ambulance', []],
    'service vehicle' => ['Service Vehicle', []],
    'suv' => ['SUV', []],
    'motorcycle' => ['Motorcycle', ['powertrain_type' => 'gasoline', 'fuel_type' => 'Gasoline', 'capacity' => 2, 'tank_capacity' => 12, 'current_fuel' => 6]],
]);

it('keeps non-motorcycle registration expiry on update instead of clearing it', function () {
    $manager = p4rManager();
    $vehicle = p4rVehicle(['vehicle_type' => 'Ambulance', 'registration_expiry' => '2027-01-15']);

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle, ['department' => 'Emergency']))
        ->assertOk();

    expect($vehicle->fresh()->registration_expiry->toDateString())->toBe('2027-01-15');

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle->fresh(), ['registration_expiry' => '2027-06-30']))
        ->assertOk();

    expect($vehicle->fresh()->registration_expiry->toDateString())->toBe('2027-06-30');
});

it('keeps motorcycle-only fields motorcycle-only while registration expiry survives a type change', function () {
    $manager = p4rManager();
    $motorcycle = p4rVehicle([
        'vehicle_type' => 'Motorcycle',
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'capacity' => 2,
        'helmet_available' => true,
        'registration_expiry' => '2027-03-01',
    ]);

    $this->actingAs($manager)
        ->postJson(route('vehicles.store'), p4rPayload(['helmet_available' => true]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['helmet_available']);

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $motorcycle), p4rUpdate($motorcycle, ['vehicle_type' => 'Service Vehicle', 'capacity' => 4]))
        ->assertOk();

    $fresh = $motorcycle->fresh();

    expect($fresh->helmet_available)->toBeNull()
        ->and($fresh->registration_expiry->toDateString())->toBe('2027-03-01');
});

/*
|--------------------------------------------------------------------------
| Validation
|--------------------------------------------------------------------------
*/
it('rejects invalid registration dates and combinations', function (array $fields, string $error) {
    $this->actingAs(p4rManager())
        ->postJson(route('vehicles.store'), p4rPayload($fields))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$error]);
})->with([
    'invalid expiry' => [['registration_expiry' => 'not-a-date'], 'registration_expiry'],
    'invalid insurance expiry' => [['insurance_expiry' => 'soon'], 'insurance_expiry'],
    'future registration date' => [['registration_date' => '2026-12-01'], 'registration_date'],
    'expiry before registration date' => [['registration_date' => '2026-09-10', 'registration_expiry' => '2026-09-01'], 'registration_expiry'],
    'recorded without expiry' => [['registration_record_status' => 'recorded'], 'registration_expiry'],
    'unknown record status' => [['registration_record_status' => 'lto_verified'], 'registration_record_status'],
    'identifier with symbols' => [['mv_file_number' => 'MV<script>'], 'mv_file_number'],
    'engine number on electric vehicle' => [['powertrain_type' => 'electric', 'fuel_type' => 'Electric', 'engine_number' => 'ENG-1'], 'engine_number'],
    'transfer on brand-new vehicle' => [['ownership_transfer_status' => 'pending'], 'ownership_transfer_status'],
    'completed transfer without date' => [['vehicle_condition' => 'second_hand', 'ownership_transfer_status' => 'completed'], 'ownership_transfer_completed_at'],
    'completion date on pending transfer' => [['vehicle_condition' => 'second_hand', 'ownership_transfer_status' => 'pending', 'ownership_transfer_completed_at' => '2026-09-05'], 'ownership_transfer_completed_at'],
    'transfer completed before acquisition' => [['vehicle_condition' => 'second_hand', 'ownership_transfer_status' => 'completed', 'ownership_transfer_completed_at' => '2026-08-01'], 'ownership_transfer_completed_at'],
]);

it('normalizes identifiers and rejects duplicates across vehicles', function () {
    $manager = p4rManager();

    $this->actingAs($manager)
        ->postJson(route('vehicles.store'), p4rPayload(['chassis_number' => '  jt123  abc ']))
        ->assertSuccessful();

    expect(Vehicle::query()->whereNotNull('chassis_number')->value('chassis_number'))->toBe('JT123 ABC');

    $this->actingAs($manager)
        ->postJson(route('vehicles.store'), p4rPayload(['chassis_number' => 'jt123 abc']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['chassis_number']);
});

it('does not require an engine number for battery-electric vehicles', function () {
    $this->actingAs(p4rManager())
        ->postJson(route('vehicles.store'), p4rPayload([
            'powertrain_type' => 'electric',
            'fuel_type' => 'Electric',
            'tank_capacity' => null,
            'current_fuel' => 0,
            'mv_file_number' => 'MV-0001',
        ]))
        ->assertSuccessful();

    $vehicle = Vehicle::query()->where('powertrain_type', 'electric')->firstOrFail();

    expect(p4rAssess($vehicle)['information_gaps'])->not->toContain('Engine number is not recorded.');
    expect(p4rAssess(p4rVehicle())['information_gaps'])->toContain('Engine number is not recorded.');
});

/*
|--------------------------------------------------------------------------
| Brand-new and second-hand workflows, plate policy
|--------------------------------------------------------------------------
*/
it('keeps the plate number required when the existing setting requires it, even with a conduction sticker', function () {
    $payload = p4rPayload(['conduction_sticker_number' => 'CS-12345']);
    unset($payload['plate_number']);

    $this->actingAs(p4rManager())
        ->postJson(route('vehicles.store'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['plate_number']);
});

it('records a brand-new vehicle with only a temporary identifier when the plate setting allows it, without marking it compliant', function () {
    FleetSetting::query()->create(['settings' => ['vehicles' => ['requirePlateNumber' => false]]]);
    $payload = p4rPayload([
        'conduction_sticker_number' => 'cs-12345',
        'registration_record_status' => 'pending',
    ]);
    unset($payload['plate_number']);

    $this->actingAs(p4rManager())
        ->postJson(route('vehicles.store'), $payload)
        ->assertSuccessful();

    $vehicle = Vehicle::query()->where('conduction_sticker_number', 'CS-12345')->firstOrFail();
    $assessment = p4rAssess($vehicle);

    expect($vehicle->plate_number)->toBeNull()
        ->and($assessment['registration']['state'])->toBe('pending_documentation')
        ->and($assessment['identification']['label'])->toBe('Temporary identifier only')
        ->and(implode(' ', $assessment['information_gaps']))->toContain('not proof of road authorization')
        ->and($assessment['ownership_transfer']['applicable'])->toBeFalse();
});

it('tracks a second-hand ownership transfer through completion without collecting previous-owner data', function () {
    $manager = p4rManager();

    $this->actingAs($manager)
        ->postJson(route('vehicles.store'), p4rPayload([
            'vehicle_condition' => 'second_hand',
            'certificate_of_registration_number' => 'CR-778899',
            'official_receipt_number' => 'OR-112233',
            'registration_record_status' => 'recorded',
            'registration_expiry' => '2027-02-28',
            'ownership_transfer_status' => 'pending',
            'previous_owner_name' => 'Should Not Be Stored',
        ]))
        ->assertSuccessful();

    $vehicle = Vehicle::query()->where('certificate_of_registration_number', 'CR-778899')->firstOrFail();

    expect(Schema::hasColumn('vehicles', 'previous_owner_name'))->toBeFalse()
        ->and(p4rAssess($vehicle)['ownership_transfer']['label'])->toBe('Transfer pending')
        ->and(p4rAssess($vehicle)['registration']['state'])->toBe('valid');

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle, [
            'ownership_transfer_status' => 'completed',
            'ownership_transfer_completed_at' => '2026-10-01',
        ]))
        ->assertOk();

    $completed = p4rAssess($vehicle);

    expect($completed['ownership_transfer']['state'])->toBe('completed')
        ->and($completed['ownership_transfer']['completed_at'])->toBe('2026-10-01');

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle->fresh(), ['ownership_transfer_status' => 'pending', 'ownership_transfer_completed_at' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['registration_change_reason']);
});

it('distinguishes brand-new and second-hand workflows in the assessment', function () {
    $brandNew = p4rAssess(p4rVehicle());
    $secondHand = p4rAssess(p4rVehicle(['vehicle_condition' => 'second_hand']));

    expect($brandNew['ownership_transfer']['state'])->toBe('not_applicable')
        ->and($secondHand['ownership_transfer']['state'])->toBe('not_recorded')
        ->and($secondHand['information_gaps'])->toContain('Ownership transfer status is not recorded for this second-hand vehicle.');
});

it('preserves registration and transfer history when the condition or unrelated fields change', function () {
    $manager = p4rManager();
    $vehicle = p4rVehicle([
        'vehicle_condition' => 'second_hand',
        'mv_file_number' => 'MV-555',
        'registration_expiry' => '2027-04-01',
        'ownership_transfer_status' => 'in_progress',
    ]);

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle, ['vehicle_condition' => 'brand_new', 'department' => 'Admin']))
        ->assertOk();

    $fresh = $vehicle->fresh();

    expect($fresh->mv_file_number)->toBe('MV-555')
        ->and($fresh->registration_expiry->toDateString())->toBe('2027-04-01')
        ->and($fresh->ownership_transfer_status)->toBe('in_progress');
});

/*
|--------------------------------------------------------------------------
| Compliance assessment
|--------------------------------------------------------------------------
*/
it('derives registration and insurance states from recorded dates', function (?string $date, string $state) {
    $vehicle = p4rVehicle(['registration_expiry' => $date, 'insurance_expiry' => $date]);
    $assessment = p4rAssess($vehicle);

    expect($assessment['registration']['state'])->toBe($state)
        ->and($assessment['insurance']['state'])->toBe($state)
        ->and($assessment['registration']['label'])->toBe(VehicleRegistrationService::STATE_LABELS[$state]);
})->with([
    'unknown' => [null, 'not_recorded'],
    'valid' => ['2027-06-01', 'valid'],
    'expiring in 60-day window' => ['2026-12-10', 'expiring_soon'],
    'expiring today' => ['2026-10-22', 'expiring_soon'],
    'expired yesterday' => ['2026-10-21', 'expired'],
]);

it('keeps registration, insurance and transfer states independent and never claims LTO verification', function () {
    $vehicle = p4rVehicle([
        'vehicle_condition' => 'second_hand',
        'registration_expiry' => '2026-10-01',
        'insurance_expiry' => '2027-10-01',
        'ownership_transfer_status' => 'completed',
        'ownership_transfer_completed_at' => '2026-09-15',
        'registration_record_status' => 'reviewed',
    ]);
    $assessment = p4rAssess($vehicle);

    expect($assessment['registration']['state'])->toBe('expired')
        ->and($assessment['insurance']['state'])->toBe('valid')
        ->and($assessment['ownership_transfer']['state'])->toBe('completed')
        ->and($assessment['basis'])->toContain('Not verified with the LTO')
        ->and(json_encode($assessment))->not->toContain('Verified by LTO');
});

it('stamps internal review metadata only when a manager marks the record reviewed', function () {
    $manager = p4rManager();
    $vehicle = p4rVehicle(['registration_expiry' => '2027-04-01']);

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle, ['registration_record_status' => 'reviewed', 'registration_expiry' => '2027-04-01']))
        ->assertOk();

    $fresh = $vehicle->fresh();

    expect($fresh->registration_reviewed_by)->toBe($manager->id)
        ->and($fresh->registration_reviewed_at)->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| RBAC, audit and exposure
|--------------------------------------------------------------------------
*/
it('requires a reason to correct recorded values but not to renew an expiry', function () {
    $manager = p4rManager();
    $vehicle = p4rVehicle(['mv_file_number' => 'MV-1000', 'registration_expiry' => '2026-11-01', 'insurance_expiry' => '2026-11-15']);

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle, ['registration_expiry' => '2027-11-01', 'insurance_expiry' => '2027-11-15']))
        ->assertOk();

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle->fresh(), ['mv_file_number' => 'MV-2000']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['registration_change_reason']);

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle->fresh(), ['registration_expiry' => '2027-01-01']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['registration_change_reason']);

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle->fresh(), ['mv_file_number' => 'MV-2000', 'registration_change_reason' => 'Typo in MV file number']))
        ->assertOk();

    $logs = AuditLog::query()->where('auditable_id', $vehicle->id)->whereIn('action', ['Registration Renewed', 'Insurance Renewed', 'Registration Record Updated'])->get();

    expect($vehicle->fresh()->mv_file_number)->toBe('MV-2000')
        ->and($logs->pluck('action')->all())->toContain('Registration Renewed', 'Insurance Renewed', 'Registration Record Updated')
        ->and($logs->firstWhere('action', 'Registration Renewed')->old_values['registration_expiry'])->toBe('2026-11-01')
        ->and($logs->firstWhere('action', 'Registration Record Updated')->description)->toContain('Typo in MV file number')
        ->and(json_encode($logs->toArray()))->not->toContain('MV-1000')
        ->and(json_encode($logs->toArray()))->not->toContain('MV-2000')
        ->and($logs->firstWhere('action', 'Registration Record Updated')->new_values['mv_file_number'])->toBe('••••2000');
});

it('round-trips the insurance expiry through the edit form without shifting the date', function () {
    $manager = p4rManager();
    $vehicle = p4rVehicle(['insurance_expiry' => '2027-05-31']);

    $served = $this->actingAs($manager)
        ->getJson(route('vehicles.show', $vehicle))
        ->assertOk()
        ->json('vehicle.insurance_expiry');

    // The edit form keeps the first ten characters of the served value, as vehicle-registration.js does.
    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle->fresh(), ['insurance_expiry' => substr((string) $served, 0, 10)]))
        ->assertOk();

    expect($served)->toBe('2027-05-31')
        ->and($vehicle->fresh()->insurance_expiry->toDateString())->toBe('2027-05-31');
});

it('rejects registration changes from roles without the full vehicle update path', function (string $role, int $status) {
    $vehicle = p4rVehicle(['mv_file_number' => 'MV-1000', 'registration_expiry' => '2027-01-01']);
    $user = User::factory()->create(['role' => $role]);

    $response = $this->actingAs($user)->putJson(route('vehicles.update', $vehicle), [
        'status' => $vehicle->status,
        'readiness_status' => $vehicle->readiness_status,
        'mv_file_number' => 'MV-9999',
        'registration_expiry' => '2030-01-01',
    ]);

    if ($status === 403) {
        $response->assertForbidden();
    }

    expect($vehicle->fresh()->mv_file_number)->toBe('MV-1000')
        ->and($vehicle->fresh()->registration_expiry->toDateString())->toBe('2027-01-01');
})->with([
    'maintenance limited branch' => ['maintenance', 200],
    'dispatcher' => ['dispatcher', 403],
    'driver' => ['driver', 403],
    'department head' => ['department_head', 403],
    'it admin without update permission' => ['it_admin', 403],
]);

it('keeps registration identifiers out of list, serialized and unrelated payloads', function () {
    $manager = p4rManager();
    $vehicle = p4rVehicle([
        'mv_file_number' => 'MVSECRET123',
        'chassis_number' => 'CHASSISSECRET9',
        'official_receipt_number' => 'ORSECRET77',
        'insurance_policy_number' => 'POLICYSECRET1',
    ]);

    $list = $this->actingAs($manager)->getJson('/fleet/search')->assertOk()->getContent();

    expect($list)->not->toContain('MVSECRET123')->not->toContain('CHASSISSECRET9')
        ->and(json_encode($vehicle->fresh()->toArray()))->not->toContain('MVSECRET123')->not->toContain('POLICYSECRET1')
        ->and(json_encode(app(DispatchSuitabilityService::class)->evaluate(p4rReservation(), $vehicle->fresh())))->not->toContain('ORSECRET77');

    $this->actingAs($manager)->getJson(route('vehicles.show', $vehicle))
        ->assertOk()
        ->assertJsonPath('registration.identifiers.mv_file_number', 'MVSECRET123')
        ->assertJsonPath('registration.identifiers_masked', false)
        ->assertJsonMissingPath('vehicle.mv_file_number');

    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $masked = $this->actingAs($dispatcher)->getJson(route('vehicles.show', $vehicle))
        ->assertOk()
        ->assertJsonPath('registration.identifiers_masked', true)
        ->assertJsonPath('registration.identifiers.mv_file_number', '••••T123');

    expect($masked->getContent())->not->toContain('MVSECRET123')->not->toContain('POLICYSECRET1');
});

/*
|--------------------------------------------------------------------------
| Renewal reminders
|--------------------------------------------------------------------------
*/
it('creates registration and insurance reminders from the scheduled command for authorized active users only', function () {
    Mail::fake();
    Notification::fake();

    $manager = p4rManager();
    $inactive = User::factory()->create(['role' => 'fleet_manager', 'status' => 'inactive']);
    $maintenance = User::factory()->create(['role' => 'maintenance']);
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $driver = User::factory()->create(['role' => 'driver']);

    $expiring = p4rVehicle(['vehicle_type' => 'Ambulance', 'registration_expiry' => '2026-11-10', 'insurance_expiry' => '2026-10-25']);
    $expired = p4rVehicle(['registration_expiry' => '2026-10-01']);
    p4rVehicle(['registration_expiry' => '2027-06-01', 'insurance_expiry' => '2027-06-01']);
    p4rVehicle();
    p4rVehicle(['registration_expiry' => '2026-10-23', 'archived_at' => now()]);

    expect(auth()->check())->toBeFalse();

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();
    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    $keys = FleetNotification::query()->where('user_id', $manager->id)->pluck('event_key')->sort()->values()->all();

    expect($keys)->toBe(collect([
        "vehicle_compliance:insurance:{$expiring->id}:2026-10-25:expiring_7_days",
        "vehicle_compliance:registration:{$expired->id}:2026-10-01:expired",
        "vehicle_compliance:registration:{$expiring->id}:2026-11-10:expiring_30_days",
    ])->sort()->values()->all())
        ->and(FleetNotification::query()->where('user_id', $manager->id)->where('event_key', "vehicle_compliance:registration:{$expired->id}:2026-10-01:expired")->value('title'))->toBe('Registration Expired');

    foreach ([$inactive, $maintenance, $dispatcher, $driver] as $other) {
        expect(FleetNotification::query()->where('user_id', $other->id)->where('event_key', 'like', 'vehicle_compliance:%')->count())->toBe(0);
    }

    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('moves to a new reminder stage as the date approaches and stops after renewal', function () {
    $manager = p4rManager();
    $vehicle = p4rVehicle(['registration_expiry' => '2026-11-20']);

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Asia/Manila'));
    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    $keys = FleetNotification::query()->where('user_id', $manager->id)->pluck('event_key')->all();

    expect($keys)->toHaveCount(2)
        ->toContain("vehicle_compliance:registration:{$vehicle->id}:2026-11-20:expiring_30_days")
        ->toContain("vehicle_compliance:registration:{$vehicle->id}:2026-11-20:expiring_7_days");

    $this->actingAs($manager)
        ->putJson(route('vehicles.update', $vehicle), p4rUpdate($vehicle, ['registration_expiry' => '2027-11-20']))
        ->assertOk();

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    expect(FleetNotification::query()->where('user_id', $manager->id)->count())->toBe(2)
        ->and(FleetNotification::query()->where('event_key', 'like', '%2027-11-20%')->count())->toBe(0);
});

it('creates no reminders for unknown dates and keeps maintenance and license reminders intact', function () {
    $manager = p4rManager();
    p4rVehicle();
    p4rVehicle(['vehicle_type' => 'Motorcycle', 'powertrain_type' => 'gasoline', 'fuel_type' => 'Gasoline', 'capacity' => 2]);

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    expect(FleetNotification::query()->where('user_id', $manager->id)->where('event_key', 'like', 'vehicle_compliance:%')->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Dispatch safety
|--------------------------------------------------------------------------
*/
it('blocks expired registration for every vehicle type, including emergencies, without blocking unrecorded legacy data', function (string $type, string $priority) {
    $service = app(DispatchSuitabilityService::class);
    $reservation = p4rReservation(['priority' => $priority]);
    $expired = p4rDispatchVehicle(['vehicle_type' => $type, 'registration_expiry' => '2026-10-21']);
    $unrecorded = p4rDispatchVehicle(['vehicle_type' => $type === 'Motorcycle' ? 'Service Vehicle' : $type]);

    $blocked = $service->evaluate($reservation, $expired->fresh());
    $legacy = $service->evaluate($reservation, $unrecorded->fresh());

    expect($blocked['status'])->toBe('not_recommended')
        ->and($blocked['blocking_concerns'])->toContain('Registration has expired.')
        ->and($legacy['registration']['state'])->toBe('not_recorded')
        ->and($legacy['status'])->not->toBe('not_recommended')
        ->and($legacy['information_gaps'])->toContain('Registration expiry is not recorded; registration validity is unconfirmed.');
})->with([
    'ambulance emergency' => ['Ambulance', 'Emergency'],
    'service vehicle normal' => ['Service Vehicle', 'Normal'],
    'suv urgent' => ['SUV', 'Urgent'],
]);

it('keeps expired insurance blocking as before', function () {
    $result = app(DispatchSuitabilityService::class)->evaluate(
        p4rReservation(['priority' => 'Emergency']),
        p4rDispatchVehicle(['insurance_expiry' => '2026-10-01'])->fresh(),
    );

    expect($result['status'])->toBe('not_recommended')
        ->and($result['blocking_concerns'])->toContain('Insurance has expired.');
});

it('never offers or accepts a non-motorcycle with expired registration as a dispatch pair', function () {
    $reservation = p4rReservation(['priority' => 'Emergency']);
    $expired = p4rDispatchVehicle(['vehicle_type' => 'Ambulance', 'registration_expiry' => '2026-10-01']);
    $driver = p4rDriver();

    $pairs = collect(app(DispatchSuitabilityService::class)->comparePairs($reservation)['candidates'])
        ->where('vehicle_id', $expired->id);

    expect($pairs)->not->toBeEmpty()
        ->and($pairs->every(fn (array $pair): bool => $pair['pair_selectable'] === false))->toBeTrue();

    expect(fn () => app(DispatchAssignmentService::class)->validateManualPair($reservation, $expired->id, $driver->id))
        ->toThrow(RuntimeException::class, 'Registration has expired.');
});

/*
|--------------------------------------------------------------------------
| Vehicle Management UI
|--------------------------------------------------------------------------
*/
it('renders registration sections for every vehicle type in the add, edit and view modals', function () {
    $html = $this->actingAs(p4rManager())->get(route('fleet'))->assertOk()->getContent();

    expect($html)->toContain('id="vehicleRegistrationExpiry"')
        ->toContain('id="editVehicleRegistrationExpiry"')
        ->toContain('id="editVehicleRegistrationChangeReason"')
        ->toContain('id="editVehicleInsuranceExpiry"')
        ->toContain('id="vehicleConductionSticker"')
        ->toContain('id="viewRegistrationGaps"')
        ->toContain('Internally reviewed')
        ->toContain('is not proof of road authorization')
        ->toContain('assets/js/vehicle/vehicle-registration.js')
        ->not->toContain('id="vehiclePreviousOwner')
        ->not->toMatch('/verified by (the )?LTO/i');

    expect(substr_count($html, 'id="vehicleRegistrationExpiry"'))->toBe(1)
        ->and(preg_match('/<div[^>]*data-motorcycle-field[^>]*>\s*<label for="vehicleRegistrationExpiry"/', $html))->toBe(0);
});
