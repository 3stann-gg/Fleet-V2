<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOdometerCorrection;
use App\Services\VehicleOdometerService;
use Carbon\Carbon;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 14, 9, 0, 0, config('app.timezone')));
});

afterEach(function () {
    Carbon::setTestNow();
});

function ocUser(string $role): User
{
    return User::factory()->create(['role' => $role, 'status' => 'active']);
}

function ocVehicle(float $reading = 15000, array $attributes = []): Vehicle
{
    $vehicle = Vehicle::query()->create(array_merge([
        'plate_number' => fake()->unique()->bothify('OC-####'),
        'vehicle_type' => 'Service Vehicle',
        'lto_vehicle_category' => 'M1',
        'department' => 'Operations',
        'brand' => 'Odometer',
        'model' => 'Correction',
        'capacity' => 4,
        'powertrain_type' => 'gasoline',
        'fuel_type' => 'Gasoline',
        'tank_capacity' => 50,
        'current_fuel' => 35,
        'current_odometer' => $reading,
        'transmission_type' => 'automatic',
        'status' => 'Available',
        'readiness_status' => 'ready',
    ], $attributes));
    $vehicle->forceFill([
        'odometer_status' => VehicleOdometerService::STATUS_CONFIRMED,
        'odometer_source' => 'fuel_log',
        'odometer_recorded_at' => now()->subDay(),
    ])->save();

    return $vehicle->fresh();
}

/** @return array<string, mixed> */
function ocRequestPayload(array $overrides = []): array
{
    return array_merge([
        'corrected_reading_km' => 1500,
        'reason' => 'Fuel log typed 15000 instead of 1500; dashboard shows 1,503 km.',
        'evidence_reference' => 'Dashboard photo IMG-2026-12-14',
    ], $overrides);
}

function ocRequest(Vehicle $vehicle, User $requester, array $overrides = []): VehicleOdometerCorrection
{
    test()->actingAs($requester)
        ->postJson(route('vehicles.odometer-corrections.store', $vehicle), ocRequestPayload($overrides))
        ->assertCreated();

    return VehicleOdometerCorrection::query()->where('vehicle_id', $vehicle->id)->latest('id')->firstOrFail();
}

/*
|--------------------------------------------------------------------------
| Requesting
|--------------------------------------------------------------------------
*/

it('records a pending correction without changing the odometer', function (string $role) {
    $vehicle = ocVehicle();
    $requester = ocUser($role);

    $this->actingAs($requester)
        ->postJson(route('vehicles.odometer-corrections.store', $vehicle), ocRequestPayload())
        ->assertCreated()
        ->assertJsonPath('odometer_correction.pending.corrected_reading_km', 1500)
        ->assertJsonPath('odometer_correction.pending.can_review', false)
        ->assertJsonPath('odometer_correction.can_request', false);

    $correction = VehicleOdometerCorrection::query()->sole();
    $log = AuditLog::query()->where('action', 'Odometer Correction Requested')->sole();

    expect($correction)
        ->status->toBe(VehicleOdometerCorrection::STATUS_PENDING)
        ->requested_by->toBe($requester->id)
        ->and((float) $correction->current_reading_km)->toBe(15000.0)
        ->and($correction->current_source)->toBe('fuel_log')
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(15000.0)
        ->and($log->auditable_id)->toBe($vehicle->id)
        ->and($log->new_values)->toMatchArray(['corrected_reading_km' => 1500, 'requested_reading_km' => 15000]);
})->with(['maintenance', 'fleet_manager']);

it('rejects correction requests that are not lower, unexplained or against no confirmed reading', function (array $payload, ?string $odometerStatus, string $error) {
    $vehicle = ocVehicle();

    if ($odometerStatus !== null) {
        $vehicle->forceFill(['odometer_status' => $odometerStatus, 'current_odometer' => 0])->save();
    }

    $this->actingAs(ocUser('maintenance'))
        ->postJson(route('vehicles.odometer-corrections.store', $vehicle), ocRequestPayload($payload))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);

    expect(VehicleOdometerCorrection::query()->count())->toBe(0);
})->with([
    'equal reading' => [['corrected_reading_km' => 15000], null, 'corrected_reading_km'],
    'higher reading' => [['corrected_reading_km' => 16000], null, 'corrected_reading_km'],
    'negative reading' => [['corrected_reading_km' => -1], null, 'corrected_reading_km'],
    'missing reading' => [['corrected_reading_km' => null], null, 'corrected_reading_km'],
    'short reason' => [['reason' => 'typo'], null, 'reason'],
    'unknown odometer' => [[], VehicleOdometerService::STATUS_UNKNOWN, 'corrected_reading_km'],
]);

it('allows only one pending correction per vehicle', function () {
    $vehicle = ocVehicle();
    ocRequest($vehicle, ocUser('maintenance'));

    $this->actingAs(ocUser('maintenance'))
        ->postJson(route('vehicles.odometer-corrections.store', $vehicle), ocRequestPayload(['corrected_reading_km' => 1400]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This vehicle already has an odometer correction waiting for approval.');

    expect(VehicleOdometerCorrection::query()->count())->toBe(1);
});

it('refuses corrections for archived vehicles', function () {
    $vehicle = ocVehicle(attributes: ['archived_at' => now()]);

    $this->actingAs(ocUser('maintenance'))
        ->postJson(route('vehicles.odometer-corrections.store', $vehicle), ocRequestPayload())
        ->assertUnprocessable();

    expect(VehicleOdometerCorrection::query()->count())->toBe(0);
});

it('forbids requests from roles that cannot update vehicles', function (string $role) {
    $vehicle = ocVehicle();

    $this->actingAs(ocUser($role))
        ->postJson(route('vehicles.odometer-corrections.store', $vehicle), ocRequestPayload())
        ->assertForbidden();

    expect(VehicleOdometerCorrection::query()->count())->toBe(0);
})->with(['dispatcher', 'it_admin', 'driver', 'department_head']);

/*
|--------------------------------------------------------------------------
| Reviewing
|--------------------------------------------------------------------------
*/

it('applies an approved correction and lets later readings move forward from it', function () {
    $vehicle = ocVehicle();
    $correction = ocRequest($vehicle, ocUser('maintenance'));
    $approver = ocUser('fleet_manager');

    $this->actingAs($approver)
        ->postJson(route('vehicles.odometer-corrections.approve', $correction), ['review_note' => 'Matches the dashboard photo.'])
        ->assertSuccessful()
        ->assertJsonPath('odometer_state.reading_km', 1500)
        ->assertJsonPath('odometer_state.source', 'odometer_correction')
        ->assertJsonPath('odometer_correction.pending', null)
        ->assertJsonPath('odometer_correction.history.0.status', 'approved');

    $vehicle->refresh();
    $log = AuditLog::query()->where('action', 'Odometer Correction Approved')->sole();

    expect((float) $vehicle->current_odometer)->toBe(1500.0)
        ->and($vehicle->odometer_status)->toBe(VehicleOdometerService::STATUS_CONFIRMED)
        ->and($vehicle->odometer_source)->toBe('odometer_correction')
        ->and($correction->fresh())
        ->status->toBe(VehicleOdometerCorrection::STATUS_APPROVED)
        ->reviewed_by->toBe($approver->id)
        ->review_note->toBe('Matches the dashboard photo.')
        ->and($log->user_id)->toBe($approver->id)
        ->and($log->old_values)->toMatchArray(['current_odometer' => 15000])
        ->and($log->new_values)->toMatchArray(['current_odometer' => 1500, 'odometer_source' => 'odometer_correction']);

    $outcome = app(VehicleOdometerService::class)->record($vehicle, 1620, now()->addHour(), 'fuel_log');

    expect($outcome)->toBe('advanced')
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(1620.0);
});

it('never lets the requester approve or reject their own correction', function (string $action) {
    $vehicle = ocVehicle();
    $manager = ocUser('fleet_manager');
    $correction = ocRequest($vehicle, $manager);

    $this->actingAs($manager)
        ->postJson(route("vehicles.odometer-corrections.{$action}", $correction), ['review_note' => 'Self review attempt.'])
        ->assertForbidden()
        ->assertJsonPath('message', 'You requested this correction, so a different approver must review it.');

    expect($correction->fresh()->status)->toBe(VehicleOdometerCorrection::STATUS_PENDING)
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(15000.0);
})->with(['approve', 'reject']);

it('forbids review by roles without the approval permission', function (string $role, string $action) {
    $vehicle = ocVehicle();
    $correction = ocRequest($vehicle, ocUser('fleet_manager'));

    $this->actingAs(ocUser($role))
        ->postJson(route("vehicles.odometer-corrections.{$action}", $correction), ['review_note' => 'Not my decision.'])
        ->assertForbidden();

    expect($correction->fresh()->status)->toBe(VehicleOdometerCorrection::STATUS_PENDING)
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(15000.0);
})->with(['maintenance', 'dispatcher', 'it_admin'])->with(['approve', 'reject']);

it('refuses to apply a correction once the odometer has changed since the request', function () {
    $vehicle = ocVehicle();
    $correction = ocRequest($vehicle, ocUser('maintenance'));
    app(VehicleOdometerService::class)->record($vehicle->fresh(), 15100, now(), 'fuel_log');

    $this->actingAs(ocUser('fleet_manager'))
        ->postJson(route('vehicles.odometer-corrections.approve', $correction))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The odometer changed after this request was made (now 15,100 km). Reject this request and submit a new one against the current reading.');

    expect($correction->fresh()->status)->toBe(VehicleOdometerCorrection::STATUS_PENDING)
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(15100.0);
});

it('requires a note to reject and leaves the odometer unchanged', function () {
    $vehicle = ocVehicle();
    $correction = ocRequest($vehicle, ocUser('maintenance'));
    $approver = ocUser('fleet_manager');

    $this->actingAs($approver)
        ->postJson(route('vehicles.odometer-corrections.reject', $correction), ['review_note' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('review_note');

    $this->postJson(route('vehicles.odometer-corrections.reject', $correction), ['review_note' => 'Dashboard shows 15,000 km.'])
        ->assertSuccessful()
        ->assertJsonPath('odometer_correction.history.0.status', 'rejected')
        ->assertJsonPath('odometer_correction.can_request', true);

    expect($correction->fresh())
        ->status->toBe(VehicleOdometerCorrection::STATUS_REJECTED)
        ->review_note->toBe('Dashboard shows 15,000 km.')
        ->and((float) $vehicle->fresh()->current_odometer)->toBe(15000.0)
        ->and(AuditLog::query()->where('action', 'Odometer Correction Rejected')->count())->toBe(1);
});

it('reviews a correction only once', function (string $first, string $second) {
    $vehicle = ocVehicle();
    $correction = ocRequest($vehicle, ocUser('maintenance'));
    $this->actingAs(ocUser('fleet_manager'));

    $this->postJson(route("vehicles.odometer-corrections.{$first}", $correction), ['review_note' => 'First review.'])->assertSuccessful();
    $this->postJson(route("vehicles.odometer-corrections.{$second}", $correction), ['review_note' => 'Second review.'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This odometer correction has already been reviewed.');

    expect($correction->fresh()->review_note)->toBe('First review.');
})->with([['approve', 'approve'], ['approve', 'reject'], ['reject', 'approve']]);

/*
|--------------------------------------------------------------------------
| Vehicle details
|--------------------------------------------------------------------------
*/

it('shows each user only the correction actions they may take', function () {
    $vehicle = ocVehicle();
    $requester = ocUser('fleet_manager');
    ocRequest($vehicle, $requester);

    $this->actingAs(ocUser('fleet_manager'))->getJson(route('vehicles.show', $vehicle))
        ->assertSuccessful()
        ->assertJsonPath('odometer_correction.pending.can_review', true)
        ->assertJsonPath('odometer_correction.can_request', false);

    $this->actingAs($requester)->getJson(route('vehicles.show', $vehicle))
        ->assertJsonPath('odometer_correction.pending.can_review', false)
        ->assertJsonPath('odometer_correction.pending.review_blocked_reason', 'You requested this correction, so a different approver must review it.');

    $this->actingAs(ocUser('maintenance'))->getJson(route('vehicles.show', $vehicle))
        ->assertJsonPath('odometer_correction.pending.can_review', false)
        ->assertJsonPath('odometer_correction.pending.review_blocked_reason', null);
});

it('offers a request only to users who may update vehicles with a confirmed reading', function () {
    $vehicle = ocVehicle();

    $this->actingAs(ocUser('maintenance'))->getJson(route('vehicles.show', $vehicle))
        ->assertJsonPath('odometer_correction.can_request', true);
    $this->actingAs(ocUser('dispatcher'))->getJson(route('vehicles.show', $vehicle))
        ->assertJsonPath('odometer_correction.can_request', false);

    $vehicle->forceFill(['odometer_status' => VehicleOdometerService::STATUS_UNKNOWN, 'current_odometer' => 0])->save();

    $this->actingAs(ocUser('maintenance'))->getJson(route('vehicles.show', $vehicle))
        ->assertJsonPath('odometer_correction.can_request', false);
});

it('loads the correction panel script and container on the fleet page', function () {
    $this->actingAs(ocUser('fleet_manager'))->get(route('fleet'))
        ->assertSuccessful()
        ->assertSee('assets/js/vehicle/vehicle-odometer-correction.js', false)
        ->assertSee('id="viewOdometerCorrection"', false);
});
