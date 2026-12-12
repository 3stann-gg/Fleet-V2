<?php

use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\FinanceExpensePayload;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 23:30:00', 'Asia/Manila'));
});

function p6aFuelLog(string $date = '2026-12-10'): FuelLog
{
    $vehicle = Vehicle::query()->create([
        'plate_number' => fake()->unique()->bothify('P6A-####'),
        'vehicle_type' => 'Service Vehicle',
        'brand' => 'Edit',
        'model' => 'Date',
        'capacity' => 4,
        'powertrain_type' => 'diesel',
        'fuel_type' => 'Diesel',
        'tank_capacity' => 100,
        'current_fuel' => 20,
        'current_odometer' => 1500,
        'status' => 'Available',
        'readiness_status' => 'ready',
    ]);
    $driver = Driver::query()->create([
        'first_name' => 'Edit',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P6A-LIC-####'),
        'license_class' => 'Professional',
        'license_expiry' => '2027-12-31',
        'contact_number' => '09170000000',
        'status' => 'Available',
    ]);

    return FuelLog::query()->create([
        'fuel_number' => fake()->unique()->bothify('P6A-FUEL-####'),
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'fuel_amount' => 20,
        'cost_per_liter' => 60,
        'cost' => 1200,
        'odometer' => 1500,
        'date' => $date,
        'refuel_time' => '08:00:00',
        'fuel_type' => 'Diesel',
    ]);
}

/** @return array<string, mixed> */
function p6aEditPayload(array $overrides = []): array
{
    return array_merge([
        'date' => '2026-12-09',
        'refuel_time' => '09:15',
        'cost_per_liter' => '61.50',
        'fuel_station' => null,
        'receipt_number' => 'OR-001',
        'payment_method' => 'Cash',
        'notes' => 'Corrected receipt details',
    ], $overrides);
}

function p6aEditor(string $role = 'maintenance'): User
{
    return User::factory()->create(['role' => $role]);
}

it('allows an authorized edit of a past or same-day Manila date and recalculates the cost', function (string $date) {
    $fuelLog = p6aFuelLog();

    $this->actingAs(p6aEditor())->putJson(route('fuel.update', $fuelLog), p6aEditPayload(['date' => $date]))
        ->assertSuccessful()
        ->assertJsonPath('fuelLog.cost', '1230.00');

    expect($fuelLog->fresh()->date->toDateString())->toBe($date);
})->with([
    'earlier date' => ['2026-12-09'],
    'today in Manila' => ['2026-12-11'],
]);

it('rejects moving a fuel transaction to a future Manila date and leaves the record untouched', function (string $date) {
    $fuelLog = p6aFuelLog();
    $before = $fuelLog->fresh()->getAttributes();
    $digest = FinanceExpensePayload::sourceDigest($fuelLog->fresh());

    $this->actingAs(p6aEditor())->putJson(route('fuel.update', $fuelLog), p6aEditPayload(['date' => $date]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date');

    expect($fuelLog->fresh()->getAttributes())->toBe($before)
        ->and(FinanceExpensePayload::sourceDigest($fuelLog->fresh()))->toBe($digest);
})->with([
    'tomorrow in Manila' => ['2026-12-12'],
    'next year' => ['2027-01-15'],
]);

it('uses the Manila calendar day just after midnight, when UTC is still on the previous day', function () {
    $this->travelTo(Carbon::parse('2026-12-12 00:30:00', 'Asia/Manila'));
    $fuelLog = p6aFuelLog();

    $this->actingAs(p6aEditor())->putJson(route('fuel.update', $fuelLog), p6aEditPayload(['date' => '2026-12-12']))->assertSuccessful();
    $this->putJson(route('fuel.update', $fuelLog), p6aEditPayload(['date' => '2026-12-13']))
        ->assertUnprocessable()->assertJsonValidationErrors('date');
});

it('rejects malformed edit dates', function (mixed $date) {
    $fuelLog = p6aFuelLog();

    $this->actingAs(p6aEditor())->putJson(route('fuel.update', $fuelLog), p6aEditPayload(['date' => $date]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date');
})->with([
    'day-first format' => ['11/12/2026'],
    'date and time' => ['2026-12-10 10:00:00'],
    'not a date' => ['yesterday'],
]);

it('keeps an already future-dated legacy record editable without rewriting its date', function () {
    $fuelLog = p6aFuelLog('2026-12-20');

    $this->actingAs(p6aEditor())->putJson(route('fuel.update', $fuelLog), p6aEditPayload(['date' => '2026-12-20']))
        ->assertSuccessful();
    expect($fuelLog->fresh()->date->toDateString())->toBe('2026-12-20');

    $this->putJson(route('fuel.update', $fuelLog), p6aEditPayload(['date' => '2026-12-21']))
        ->assertUnprocessable()->assertJsonValidationErrors('date');
    expect($fuelLog->fresh()->date->toDateString())->toBe('2026-12-20');
});

it('rejects edits from roles without fuel update permission', function (string $role) {
    $fuelLog = p6aFuelLog();
    $before = $fuelLog->fresh()->getAttributes();

    $this->actingAs(p6aEditor($role))->putJson(route('fuel.update', $fuelLog), p6aEditPayload())->assertForbidden();

    expect($fuelLog->fresh()->getAttributes())->toBe($before);
})->with(['driver', 'dispatcher', 'department_head']);

it('never lets an edit change quantity, odometer, vehicle or fuel type and never writes Finance records', function () {
    $fuelLog = p6aFuelLog();
    $financeTables = ['finance_expenses', 'finance_expense_evidence_versions', 'finance_expense_requests', 'finance_expense_events', 'finance_expense_operations'];
    $counts = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), $financeTables);
    $before = $counts();

    $this->actingAs(p6aEditor())->putJson(route('fuel.update', $fuelLog), p6aEditPayload([
        'fuel_amount' => 99,
        'odometer' => 9999,
        'vehicle_id' => 999,
        'fuel_type' => 'Gasoline',
    ]))->assertSuccessful();

    $fuelLog->refresh();
    expect((float) $fuelLog->fuel_amount)->toBe(20.0)
        ->and((float) $fuelLog->odometer)->toBe(1500.0)
        ->and($fuelLog->fuel_type)->toBe('Diesel')
        ->and($counts())->toBe($before);
});
