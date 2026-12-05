<?php

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\Reservation;
use App\Models\TripLog;
use App\Models\User;
use App\Services\Clinical1\ReservationMapping;
use App\Services\ReservationCreationValidator;
use App\Services\SecureReportCsvExportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config(['clinical1.enabled' => true, 'clinical1.preview_enabled' => true]);
    $this->reviewer = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $this->receipt = DispatchReceipt::factory()->create(['request_ref' => '  synthetic-provider-reference  ', 'priority' => 'EMERGENCY']);
    $this->proposal = ['schedule_date' => today()->addDay()->toDateString(), 'schedule_time' => '10:00', 'priority' => 'routine'];
});

it('allows only the receipt-backed validation path to omit a patient name', function (): void {
    $validator = app(ReservationCreationValidator::class);
    $candidate = [...$this->proposal, 'request_type' => 'patient_transfer', 'pickup_location' => 'Synthetic ER', 'destination' => 'Synthetic Ward'];

    expect($validator->make($candidate)->errors()->has('patient_name'))->toBeTrue()
        ->and($validator->makeForClinical1($this->receipt, $candidate)->validated())
        ->toEqual($candidate);
    expect($validator->makeForClinical1($this->receipt, $candidate + ['patient_name' => null])->errors()->has('patient_name'))->toBeTrue();
    expect(fn () => $validator->makeForClinical1(DispatchReceipt::factory()->make(), $candidate))->toThrow(InvalidArgumentException::class);

    $this->receipt->request_ref = 'altered-reference';
    expect(fn () => $validator->makeForClinical1($this->receipt, $candidate))->toThrow(InvalidArgumentException::class);
});

it('keeps manual create and edit patient name validation when provenance fields are supplied', function (): void {
    $input = [
        ...$this->proposal,
        'request_type' => 'patient_transfer', 'pickup_location' => 'Synthetic ER', 'destination' => 'Synthetic Ward',
        'receipt_id' => $this->receipt->id, 'external_id' => $this->receipt->external_id,
        'request_ref' => $this->receipt->request_ref, 'source' => 'clinical1', 'reference_based' => true,
    ];
    $this->actingAs($this->reviewer)->postJson(route('reservation.store'), $input)
        ->assertUnprocessable()->assertJsonValidationErrors('patient_name');

    $this->assertDatabaseCount('reservations', 0);
    $manual = Reservation::query()->create([
        ...$this->proposal, 'reservation_number' => 'SYN-MANUAL', 'request_type' => 'staff_transport',
        'pickup_location' => 'Synthetic ER', 'destination' => 'Synthetic Ward', 'status' => 'Pending',
    ]);
    $this->putJson(route('reservation.update', $manual), $input)
        ->assertUnprocessable()->assertJsonValidationErrors('patient_name');
    expect($manual->fresh()->request_type)->toBe('staff_transport');
    $this->assertDatabaseCount('clinical1_reservation_links', 0);
});

it('evaluates a real receipt and manual schedule while keeping both approval and unresolved checks blocked', function (): void {
    $mapper = app(ReservationMapping::class);
    $result = $mapper->review($this->receipt->external_id, $this->reviewer, $this->proposal);
    expect($result['request_ref'])->toBe('  synthetic-provider-reference  ')
        ->and($result['external_id'])->toBe($this->receipt->external_id)
        ->and($result['assessment']['blockers'])->toHaveKeys(['pickup', 'destination', 'vehicle', 'internal_transfer', 'privacy_approval'])
        ->and($result['assessment']['blockers'])->not->toHaveKey('schedule')
        ->and($result['assessment']['blockers'])->not->toHaveKey('reservation_priority');

    $invalid = $mapper->review($this->receipt->external_id, $this->reviewer, [...$this->proposal, 'schedule_time' => '25:15']);
    expect($invalid['assessment']['blockers'])->toHaveKey('schedule');
    $this->travelTo(today()->setTime(16, 0));
    $past = $mapper->review($this->receipt->external_id, $this->reviewer,
        [...$this->proposal, 'schedule_date' => today()->toDateString(), 'schedule_time' => '15:00']);
    expect($past['assessment']['blockers']['schedule'])->toBe('The proposed start must be in the future.');

    DB::table('clinical1_dispatch_receipts')->where('id', $this->receipt->id)->update(['status' => 'CANCELLED']);
    $closed = $mapper->review($this->receipt->external_id, $this->reviewer, $this->proposal);
    expect($closed['assessment']['blockers'])->toHaveKey('lifecycle');

    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('clinical1_reservation_links', 0);
});

it('requires manual reviewer permissions and rejects proposed identity or assignment fields', function (): void {
    $mapper = app(ReservationMapping::class);
    $viewOnly = User::factory()->create(['role' => 'fleet_manager', 'status' => 'active']);
    expect(fn () => $mapper->review($this->receipt->external_id, $viewOnly, $this->proposal))->toThrow(AuthorizationException::class);
    expect(fn () => $mapper->review($this->receipt->external_id, $this->reviewer, [
        ...$this->proposal, 'request_ref' => 'spoofed', 'vehicle_id' => 1, 'patient_name' => null,
    ]))->toThrow(ValidationException::class);
});

it('keeps provider identifiers out of driver trip data and reports for a linked null-name reservation', function (): void {
    $driverUser = User::factory()->create(['role' => 'driver', 'status' => 'active']);
    $driver = Driver::query()->create([
        'user_id' => $driverUser->id, 'first_name' => 'Synthetic', 'last_name' => 'Driver',
        'license_number' => 'SYN-CL1-LIC', 'license_class' => 'Professional',
        'license_expiry' => today()->addYear()->toDateString(), 'contact_number' => '09000000000', 'status' => 'Available',
    ]);
    $reservation = Reservation::query()->create([
        'reservation_number' => 'SYN-REFERENCE-RSV', 'request_type' => 'patient_transfer',
        'requested_by' => $this->reviewer->id, 'pickup_location' => 'Synthetic ER', 'destination' => 'Synthetic Ward',
        'schedule_date' => today()->toDateString(), 'schedule_time' => '10:00', 'priority' => 'routine',
        'status' => 'Approved', 'driver_id' => $driver->id,
    ]);
    DB::table('clinical1_reservation_links')->insert([
        'receipt_id' => $this->receipt->id, 'reservation_id' => $reservation->id, 'reviewed_by' => $this->reviewer->id,
    ]);

    $dispatch = Dispatch::query()->create([
        'dispatch_number' => 'SYN-REFERENCE-DSP', 'reservation_id' => $reservation->id,
        'dispatch_date' => today()->toDateString(), 'departure_time' => '10:00', 'trip_status' => 'Completed',
    ]);
    $log = TripLog::query()->create([
        'dispatch_id' => $dispatch->id, 'submitted_by' => $driverUser->id, 'submitted_at' => now(),
        'start_odometer' => 100, 'end_odometer' => 102, 'distance' => 2, 'fuel_used' => 1,
    ]);

    $this->actingAs($driverUser)->getJson(route('trip-logs.show', $log))->assertOk()
        ->assertJsonPath('trip_log.dispatch.reservation.reservation_number', 'SYN-REFERENCE-RSV')
        ->assertJsonPath('trip_log.dispatch.reservation.patient_name', null)
        ->assertDontSee($this->receipt->external_id)->assertDontSee(trim($this->receipt->request_ref));
    $this->actingAs(User::factory()->create(['role' => 'driver', 'status' => 'active']))
        ->getJson(route('trip-logs.show', $log))->assertForbidden();

    $data = $this->actingAs(User::factory()->create(['role' => 'fleet_manager', 'status' => 'active']))
        ->getJson(route('reports.data'))->assertOk()->assertDontSee($this->receipt->external_id)
        ->assertDontSee(trim($this->receipt->request_ref))->json();
    $report = app(SecureReportCsvExportService::class)->build($data, 'reservations', ['date_range' => 'today']);
    expect($report['rows'][0][0])->toBe('SYN-REFERENCE-RSV')
        ->and(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain($this->receipt->external_id, trim($this->receipt->request_ref));
});
