<?php

use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\DispatchReassignment;
use App\Models\Driver;
use App\Models\FleetNotification;
use App\Models\Reservation;
use App\Models\TrafficViolation;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 14, 9, 0, 0, config('app.timezone')));
});

afterEach(function () {
    Carbon::setTestNow();
});

function ncUser(string $role): User
{
    return User::factory()->create(['role' => $role, 'status' => 'active']);
}

function ncVehicle(string $plate = 'NCA 1234'): Vehicle
{
    return Vehicle::query()->create([
        'plate_number' => $plate, 'vehicle_type' => 'Service Vehicle', 'brand' => 'Toyota', 'model' => 'NCAP Unit',
        'capacity' => 5, 'fuel_type' => 'Gasoline', 'status' => 'Available',
    ]);
}

function ncDriver(string $lastName): Driver
{
    return Driver::query()->create([
        'first_name' => 'Juan', 'last_name' => $lastName,
        'license_number' => fake()->unique()->bothify('N##-##-######'),
        'license_class' => 'B', 'license_expiry' => now()->addYear(),
        'contact_number' => '09171234567', 'status' => 'Available',
    ]);
}

function ncTrip(Vehicle $vehicle, Driver $driver, ?string $startedAt, ?string $completedAt, string $date = '2026-12-10'): Dispatch
{
    $reservation = Reservation::query()->create([
        'reservation_number' => fake()->unique()->bothify('NC-RSV-####'),
        'patient_name' => 'NCAP Trip', 'request_type' => 'Administrative Trip',
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
        'pickup_location' => 'Hospital', 'destination' => 'Clinic',
        'schedule_date' => $date, 'schedule_time' => '08:00:00', 'priority' => 'Normal', 'status' => 'Completed',
    ]);

    return Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('NC-DSP-####'),
        'reservation_id' => $reservation->id, 'dispatch_date' => $date, 'departure_time' => '08:00:00',
        'trip_status' => $completedAt ? 'Completed' : 'In Transit',
        'started_at' => $startedAt, 'completed_at' => $completedAt,
    ]);
}

/** @return array<string, mixed> */
function ncPayload(Vehicle $vehicle, array $overrides = []): array
{
    return array_merge([
        'apprehension_method' => 'ncap',
        'notice_number' => 'NCAP-2026-0001',
        'notice_date' => '2026-12-11',
        'notice_received_date' => '2026-12-12',
        'notice_plate_number' => 'nca-1234',
        'contest_deadline' => null,
        'violation_date' => '2026-12-10',
        'violation_time' => '10:15',
        'location' => 'EDSA Northbound',
        'issuing_agency' => 'MMDA',
        'violation_type' => 'traffic_signal_violation',
        'vehicle_id' => $vehicle->id,
    ], $overrides);
}

function ncNotice(Vehicle $vehicle, array $attributes = []): TrafficViolation
{
    return TrafficViolation::query()->create(array_merge([
        'apprehension_method' => 'ncap', 'notice_number' => fake()->unique()->bothify('NCAP-####'),
        'notice_date' => '2026-12-11', 'notice_received_date' => '2026-12-12', 'notice_plate_number' => 'NCA 1234',
        'contest_deadline' => '2026-12-19', 'violation_date' => '2026-12-10', 'violation_time' => '10:15',
        'violation_type' => 'traffic_signal_violation', 'vehicle_id' => $vehicle->id,
        'responsibility' => 'under_review', 'status' => 'reported',
    ], $attributes));
}

/*
|--------------------------------------------------------------------------
| Recording a notice
|--------------------------------------------------------------------------
*/

it('records an NCAP notice with a planning contest deadline and the driver match in the audit log', function () {
    $vehicle = ncVehicle();
    $driver = ncDriver('Matched');
    $trip = ncTrip($vehicle, $driver, '2026-12-10 09:30:00', '2026-12-10 11:00:00');

    $this->actingAs(ncUser('dispatcher'))
        ->postJson(route('traffic-violations.store'), ncPayload($vehicle))
        ->assertCreated()
        ->assertJsonPath('traffic_violation.apprehension_method', 'ncap')
        ->assertJsonPath('traffic_violation.contest_deadline', '2026-12-19')
        ->assertJsonPath('traffic_violation.notice_plate_number', 'NCA-1234');

    $violation = TrafficViolation::query()->sole();
    $log = AuditLog::query()->where('action', 'Violation Created')->sole();

    expect($violation->responsibility)->toBe('under_review')
        ->and($violation->driver_id)->toBeNull()
        ->and($log->description)->toContain('NCAP notice NCAP-2026-0001')
        ->and($log->new_values)->toMatchArray([
            'driver_match_state' => 'single',
            'driver_match_dispatch_ids' => [$trip->id],
            'driver_match_driver_ids' => [$driver->id],
            'plate_matches' => true,
        ]);
});

it('keeps the contest deadline printed on the notice', function () {
    $vehicle = ncVehicle();

    $this->actingAs(ncUser('dispatcher'))
        ->postJson(route('traffic-violations.store'), ncPayload($vehicle, ['contest_deadline' => '2026-12-27']))
        ->assertCreated()
        ->assertJsonPath('traffic_violation.contest_deadline', '2026-12-27');
});

it('requires the notice facts for NCAP records', function (string $field, mixed $value) {
    $vehicle = ncVehicle();

    $this->actingAs(ncUser('dispatcher'))
        ->postJson(route('traffic-violations.store'), ncPayload($vehicle, [$field => $value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(TrafficViolation::query()->count())->toBe(0);
})->with([
    'notice number' => ['notice_number', null],
    'notice date' => ['notice_date', null],
    'received date' => ['notice_received_date', null],
    'notice plate' => ['notice_plate_number', null],
    'capture time' => ['violation_time', null],
    'vehicle' => ['vehicle_id', null],
    'notice before the violation' => ['notice_date', '2026-12-09'],
    'received before the notice' => ['notice_received_date', '2026-12-10'],
    'received in the future' => ['notice_received_date', '2026-12-15'],
    'deadline before receipt' => ['contest_deadline', '2026-12-11'],
]);

it('never stores notice details on an on-site citation', function () {
    $vehicle = ncVehicle();

    $this->actingAs(ncUser('dispatcher'))
        ->postJson(route('traffic-violations.store'), ncPayload($vehicle, [
            'apprehension_method' => 'on_site', 'citation_number' => 'OVR-1',
        ]))
        ->assertCreated();

    $violation = TrafficViolation::query()->sole();

    expect($violation->isNcap())->toBeFalse()
        ->and($violation->notice_number)->toBeNull()
        ->and($violation->contest_deadline)->toBeNull()
        ->and($violation->notice_plate_number)->toBeNull();
});

it('keeps the NCAP fields when an older client edits without sending the method', function () {
    $violation = ncNotice(ncVehicle());

    $this->actingAs(ncUser('dispatcher'))
        ->putJson(route('traffic-violations.update', $violation), [
            'violation_date' => '2026-12-10', 'violation_type' => 'traffic_signal_violation', 'location' => 'Corrected',
        ])
        ->assertSuccessful();

    expect($violation->fresh())
        ->apprehension_method->toBe('ncap')
        ->notice_number->toBe($violation->notice_number)
        ->location->toBe('Corrected');
});

/*
|--------------------------------------------------------------------------
| Identifying the driver
|--------------------------------------------------------------------------
*/

it('finds the trip that had the vehicle on the road at the capture time', function () {
    $vehicle = ncVehicle();
    $driver = ncDriver('Onroad');
    $trip = ncTrip($vehicle, $driver, '2026-12-10 09:30:00', '2026-12-10 11:00:00');
    ncTrip($vehicle, ncDriver('Later'), '2026-12-10 13:00:00', '2026-12-10 14:00:00');
    ncTrip(ncVehicle('OTH 999'), ncDriver('Othercar'), '2026-12-10 09:00:00', '2026-12-10 12:00:00');

    $this->actingAs(ncUser('dispatcher'))
        ->getJson(route('traffic-violations.driver-match', ['vehicle_id' => $vehicle->id, 'violation_date' => '2026-12-10', 'violation_time' => '10:15']))
        ->assertSuccessful()
        ->assertJsonPath('state', 'single')
        ->assertJsonCount(1, 'candidates')
        ->assertJsonPath('candidates.0.dispatch_id', $trip->id)
        ->assertJsonPath('candidates.0.driver_id', $driver->id)
        ->assertJsonPath('candidates.0.driver_name', 'Juan Onroad')
        ->assertJsonPath('candidates.0.basis', 'trip_time');
});

it('counts a trip still in progress at the capture time', function () {
    $vehicle = ncVehicle();
    $trip = ncTrip($vehicle, ncDriver('Ongoing'), '2026-12-14 08:00:00', null, '2026-12-14');

    $this->actingAs(ncUser('dispatcher'))
        ->getJson(route('traffic-violations.driver-match', ['vehicle_id' => $vehicle->id, 'violation_date' => '2026-12-14', 'violation_time' => '08:45']))
        ->assertJsonPath('state', 'single')
        ->assertJsonPath('candidates.0.dispatch_id', $trip->id);
});

it('falls back to same-day dispatches only when no recorded trip covers the capture time', function () {
    $vehicle = ncVehicle();
    $trip = ncTrip($vehicle, ncDriver('Sameday'), null, null);

    $this->actingAs(ncUser('dispatcher'))
        ->getJson(route('traffic-violations.driver-match', ['vehicle_id' => $vehicle->id, 'violation_date' => '2026-12-10', 'violation_time' => '10:15']))
        ->assertJsonPath('state', 'single')
        ->assertJsonPath('candidates.0.dispatch_id', $trip->id)
        ->assertJsonPath('candidates.0.basis', 'dispatch_date');

    $this->getJson(route('traffic-violations.driver-match', ['vehicle_id' => $vehicle->id, 'violation_date' => '2026-12-09', 'violation_time' => '10:15']))
        ->assertJsonPath('state', 'none')
        ->assertJsonCount(0, 'candidates');
});

it('attributes the capture to whoever drove before or after a reassignment', function (string $reviewedAt, string $expected) {
    $originalVehicle = ncVehicle();
    $newVehicle = ncVehicle('NEW 555');
    $originalDriver = ncDriver('Original');
    $newDriver = ncDriver('Replacement');
    $trip = ncTrip($newVehicle, $newDriver, '2026-12-10 09:30:00', '2026-12-10 11:00:00');
    DispatchReassignment::query()->create([
        'dispatch_id' => $trip->id, 'requested_by' => ncUser('dispatcher')->id, 'reason' => 'Flat tire.',
        'status' => 'Approved', 'original_vehicle_id' => $originalVehicle->id, 'original_driver_id' => $originalDriver->id,
        'new_vehicle_id' => $newVehicle->id, 'new_driver_id' => $newDriver->id, 'reviewed_at' => $reviewedAt,
    ]);
    $this->actingAs(ncUser('dispatcher'));

    $original = $this->getJson(route('traffic-violations.driver-match', ['vehicle_id' => $originalVehicle->id, 'violation_date' => '2026-12-10', 'violation_time' => '10:15']));
    $replacement = $this->getJson(route('traffic-violations.driver-match', ['vehicle_id' => $newVehicle->id, 'violation_date' => '2026-12-10', 'violation_time' => '10:15']));

    if ($expected === 'original') {
        $original->assertJsonPath('state', 'single')->assertJsonPath('candidates.0.driver_id', $originalDriver->id)->assertJsonPath('candidates.0.reassigned', true);
        $replacement->assertJsonPath('state', 'none');
    } else {
        $replacement->assertJsonPath('state', 'single')->assertJsonPath('candidates.0.driver_id', $newDriver->id);
        $original->assertJsonPath('state', 'none');
    }
})->with([
    'reassigned after the capture' => ['2026-12-10 10:45:00', 'original'],
    'reassigned before the capture' => ['2026-12-10 09:45:00', 'replacement'],
]);

it('limits driver matching to users who record violations', function (string $role) {
    $vehicle = ncVehicle();

    $this->actingAs(ncUser($role))
        ->getJson(route('traffic-violations.driver-match', ['vehicle_id' => $vehicle->id, 'violation_date' => '2026-12-10']))
        ->assertForbidden();
})->with(['fleet_manager', 'it_admin', 'maintenance', 'driver']);

/*
|--------------------------------------------------------------------------
| Plate check, deadline and contest
|--------------------------------------------------------------------------
*/

it('flags a plate on the notice that does not match the vehicle', function () {
    $violation = ncNotice(ncVehicle(), ['notice_plate_number' => 'NCA 1284']);

    $this->actingAs(ncUser('fleet_manager'))
        ->getJson(route('traffic-violations.show', $violation))
        ->assertSuccessful()
        ->assertJsonPath('ncap.plate_matches', false)
        ->assertJsonPath('ncap.deadline.state', 'open')
        ->assertJsonPath('ncap.deadline.days_remaining', 5)
        ->assertJsonPath('ncap.disclaimer', 'Recorded from the notice received by the hospital. Not verified with the issuing agency; there is no government system integration.');
});

it('describes the contest deadline state', function (string $deadline, string $status, ?string $filed, string $state) {
    $violation = ncNotice(ncVehicle(), ['contest_deadline' => $deadline, 'status' => $status, 'contest_filed_date' => $filed]);

    $this->actingAs(ncUser('fleet_manager'))
        ->getJson(route('traffic-violations.show', $violation))
        ->assertJsonPath('ncap.deadline.state', $state);
})->with([
    'due soon' => ['2026-12-16', 'reported', null, 'due_soon'],
    'due today' => ['2026-12-14', 'under_review', null, 'due_today'],
    'passed' => ['2026-12-13', 'reported', null, 'passed'],
    'contested' => ['2026-12-13', 'contested', '2026-12-13', 'contested'],
    'settled' => ['2026-12-13', 'for_settlement', null, 'closed'],
]);

it('requires the filing date, on time, to mark an NCAP notice contested', function (?string $filed, ?string $error) {
    $violation = ncNotice(ncVehicle());

    $response = $this->actingAs(ncUser('fleet_manager'))
        ->putJson(route('traffic-violations.review', $violation), [
            'responsibility' => 'under_review', 'responsibility_notes' => 'Plate misread on the camera image.',
            'status' => 'contested', 'contest_filed_date' => $filed,
        ]);

    if ($error === null) {
        $response->assertSuccessful();
        expect($violation->fresh())->status->toBe('contested')
            ->and($violation->fresh()->contest_filed_date->toDateString())->toBe($filed);

        return;
    }

    $response->assertUnprocessable()->assertJsonPath('errors.contest_filed_date.0', $error);
    expect($violation->fresh())->status->toBe('reported')->contest_filed_date->toBeNull();
})->with([
    'missing' => [null, 'Enter the date the contest was filed with the issuing agency.'],
    'before receipt' => ['2026-12-11', 'The contest cannot be filed before the notice was received (2026-12-12).'],
    'in the future' => ['2026-12-15', 'The contest filed date field must be a date before or equal to today.'],
    'on time' => ['2026-12-13', null],
]);

it('refuses a contest after the contest period ended', function () {
    $violation = ncNotice(ncVehicle(), ['contest_deadline' => '2026-12-13']);

    $this->actingAs(ncUser('fleet_manager'))
        ->putJson(route('traffic-violations.review', $violation), [
            'responsibility' => 'under_review', 'responsibility_notes' => 'Late contest attempt.',
            'status' => 'contested', 'contest_filed_date' => '2026-12-14',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.contest_filed_date.0', 'The contest period on this notice ended on 2026-12-13. Record the outcome instead (for settlement, dismissed or closed).');
});

it('ignores a contest filing date on on-site citations', function () {
    $violation = TrafficViolation::factory()->create(['status' => 'reported']);

    $this->actingAs(ncUser('fleet_manager'))
        ->putJson(route('traffic-violations.review', $violation), [
            'responsibility' => 'under_review', 'responsibility_notes' => 'Driver disputes the citation.',
            'status' => 'contested', 'contest_filed_date' => '2026-12-13',
        ])
        ->assertSuccessful();

    expect($violation->fresh())->status->toBe('contested')->contest_filed_date->toBeNull();
});

it('keeps a contested notice an NCAP record', function () {
    $violation = ncNotice(ncVehicle(), ['status' => 'contested', 'contest_filed_date' => '2026-12-13']);

    $this->actingAs(ncUser('dispatcher'))
        ->putJson(route('traffic-violations.update', $violation), [
            'apprehension_method' => 'on_site', 'violation_date' => '2026-12-10', 'violation_type' => 'traffic_signal_violation',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apprehension_method');

    expect($violation->fresh()->contest_filed_date->toDateString())->toBe('2026-12-13');
});

/*
|--------------------------------------------------------------------------
| Reminders and page
|--------------------------------------------------------------------------
*/

it('reminds reviewers of NCAP contest deadlines once per stage', function () {
    $vehicle = ncVehicle();
    $soon = ncNotice($vehicle, ['contest_deadline' => '2026-12-16', 'notice_number' => 'NCAP-SOON']);
    $today = ncNotice($vehicle, ['contest_deadline' => '2026-12-14', 'notice_number' => 'NCAP-TODAY']);
    $passed = ncNotice($vehicle, ['contest_deadline' => '2026-12-10', 'notice_number' => 'NCAP-PASSED']);
    ncNotice($vehicle, ['contest_deadline' => '2026-12-30', 'notice_number' => 'NCAP-LATER']);
    ncNotice($vehicle, ['contest_deadline' => '2026-12-15', 'status' => 'contested', 'contest_filed_date' => '2026-12-13']);
    ncNotice($vehicle, ['contest_deadline' => '2026-12-15', 'status' => 'for_settlement']);
    ncNotice($vehicle, ['contest_deadline' => '2026-12-15', 'archived_at' => now()]);
    $reviewer = ncUser('fleet_manager');
    $dispatcher = ncUser('dispatcher');

    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();
    $this->artisan('fleet:maintenance-reminders')->assertSuccessful();

    $keys = FleetNotification::query()->where('user_id', $reviewer->id)->where('event_key', 'like', 'ncap_contest:%')->pluck('title', 'event_key');

    expect($keys->all())->toEqual([
        "ncap_contest:{$soon->id}:2026-12-16:due_soon" => 'NCAP Contest Deadline Soon',
        "ncap_contest:{$today->id}:2026-12-14:due_today" => 'NCAP Contest Deadline Today',
        "ncap_contest:{$passed->id}:2026-12-10:passed" => 'NCAP Contest Period Ended',
    ])->and(FleetNotification::query()->where('user_id', $dispatcher->id)->where('event_key', 'like', 'ncap_contest:%')->count())->toBe(0);
});

it('shows NCAP notices, their deadline and the due count on the violations page', function () {
    ncNotice(ncVehicle(), ['notice_number' => 'NCAP-PAGE-1', 'contest_deadline' => '2026-12-16']);
    TrafficViolation::factory()->create(['citation_number' => 'OVR-PAGE-1']);

    $this->actingAs(ncUser('dispatcher'))
        ->get(route('traffic-violations.index', ['apprehension_method' => 'ncap']))
        ->assertSuccessful()
        ->assertSee('NCAP-PAGE-1')
        ->assertSee('2 days left to contest')
        ->assertDontSee('OVR-PAGE-1')
        ->assertSee('NCAP Contest Due (3 days)')
        ->assertViewHas('overview', fn (array $overview): bool => $overview['ncap_contest_due'] === 1)
        ->assertSee('id="ncapFindDriver"', false);
});
