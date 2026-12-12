<?php

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\FinanceExpense;
use App\Models\FinanceExpenseOperation;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\FinanceExpensePayload;
use Carbon\Carbon;

/*
| Phase 8A (R-25): once Finance holds, or is about to receive, the expense for a fuel transaction,
| the operational fuel record that is its source can no longer be edited. Edits stay available
| before submission (the existing source_changed check then requires a new evidence version), after
| Finance returns the expense for correction, and after Finance definitively refused the write.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 10:00:00', 'Asia/Manila'));
});

function p8aFuelLog(): FuelLog
{
    $vehicle = Vehicle::query()->create([
        'plate_number' => fake()->unique()->bothify('P8A-####'),
        'vehicle_type' => 'Service Vehicle',
        'brand' => 'Finance',
        'model' => 'Source',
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
        'first_name' => 'Source',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('P8A-LIC-####'),
        'license_class' => 'Professional',
        'license_expiry' => '2027-12-31',
        'contact_number' => '09170000000',
        'status' => 'Available',
    ]);

    return FuelLog::query()->create([
        'fuel_number' => fake()->unique()->bothify('P8A-FUEL-####'),
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'fuel_amount' => 20,
        'cost_per_liter' => 60,
        'cost' => 1200,
        'odometer' => 1500,
        'date' => '2026-12-10',
        'refuel_time' => '08:00:00',
        'fuel_type' => 'Diesel',
        'fuel_station' => null,
        'receipt_number' => 'A-0001',
        'payment_method' => 'Company Account',
        'notes' => 'Original synthetic record',
    ]);
}

/**
 * Builds a synthetic expense with one prepared evidence version and, optionally, an accepted
 * revision, a provider status and one operation in the given state. No HTTP call is made.
 */
function p8aExpense(FuelLog $fuelLog, int $acceptedRevision = 0, ?string $providerStatus = null, ?string $operationState = null): FinanceExpense
{
    $preparer = User::factory()->create(['role' => 'maintenance']);
    $expense = FinanceExpense::query()->create([
        'source_fuel_log_id' => $fuelLog->id,
        'fuel_number' => $fuelLog->fuel_number,
        'instance_namespace' => 'SYNTHETIC',
        'fleet_transaction_id' => 'FLEET-SYNTHETIC-FLEET-FUEL-'.str_pad((string) $fuelLog->id, 6, '0', STR_PAD_LEFT),
        'document_claim' => 'synthetic-claim-'.$fuelLog->id,
        'canonical_document_claim' => 'synthetic-claim-'.$fuelLog->id,
        'cost_center_code' => 'FLEET-01',
        'budget_category' => 'Fuel',
    ]);
    $version = $expense->evidenceVersions()->create([
        'version' => 1,
        'details' => ['receipt_date' => '2026-12-10', 'total_amount' => '1200.00'],
        'source_digest' => FinanceExpensePayload::sourceDigest($fuelLog->fresh()),
        'receipt_path' => 'synthetic/receipt.pdf',
        'receipt_sha256' => hash('sha256', 'synthetic receipt'),
        'receipt_mime' => 'application/pdf',
        'receipt_size' => 17,
        'scan_state' => 'clean',
        'prepared_by' => $preparer->id,
    ]);
    $expense->forceFill([
        'accepted_revision' => $acceptedRevision,
        'provider_observation' => $providerStatus === null ? null : ['status' => $providerStatus],
        'delivery_state' => $operationState ?? ($acceptedRevision > 0 ? 'accepted' : 'draft'),
    ])->save();

    if ($acceptedRevision > 0) {
        $expense->operations()->create([
            'finance_expense_evidence_version_id' => $version->id, 'revision' => $acceptedRevision,
            'kind' => 'submit', 'payload' => ['fleet_transaction_id' => $expense->fleet_transaction_id, 'total_amount' => '1200.00'],
            'semantic_digest' => hash('sha256', 'accepted'), 'actor_id' => $preparer->id, 'state' => 'accepted', 'attempts' => 1,
        ]);
    }
    if ($operationState !== null) {
        $expense->operations()->create([
            'finance_expense_evidence_version_id' => $version->id, 'revision' => $acceptedRevision + 1,
            'kind' => $acceptedRevision > 0 ? 'correct' : 'submit',
            'payload' => ['fleet_transaction_id' => $expense->fleet_transaction_id, 'total_amount' => '1200.00'],
            'semantic_digest' => hash('sha256', 'pending'), 'actor_id' => $preparer->id, 'state' => $operationState, 'attempts' => 1,
        ]);
    }

    return $expense->fresh();
}

/** @return array<string, mixed> */
function p8aEdit(): array
{
    return [
        'date' => '2026-12-09',
        'refuel_time' => '09:15',
        'cost_per_liter' => '65.00',
        'fuel_station' => null,
        'receipt_number' => 'B-0002',
        'payment_method' => 'Cash',
        'notes' => 'Changed after submission',
    ];
}

/** @return array<string, mixed> */
function p8aFinanceState(FinanceExpense $expense): array
{
    $expense = $expense->fresh();

    return [
        'expense' => $expense->only(['accepted_revision', 'delivery_state', 'fleet_transaction_id', 'provider_observation']),
        'operations' => $expense->operations()->orderBy('revision')->get()
            ->map(fn (FinanceExpenseOperation $operation): array => [
                ...$operation->only(['id', 'revision', 'kind', 'state', 'attempts', 'semantic_digest']),
                'payload' => $operation->payload,
            ])->all(),
        'evidence' => $expense->evidenceVersions()->count(),
    ];
}

it('rejects fuel edits while Finance holds or is receiving the expense and changes nothing', function (int $acceptedRevision, ?string $providerStatus, ?string $operationState) {
    $fuelLog = p8aFuelLog();
    $expense = p8aExpense($fuelLog, $acceptedRevision, $providerStatus, $operationState);
    $before = $fuelLog->fresh()->getAttributes();
    $digest = FinanceExpensePayload::sourceDigest($fuelLog->fresh());
    $finance = p8aFinanceState($expense);

    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->putJson(route('fuel.update', $fuelLog), p8aEdit())
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'This fuel record is the source of a Finance expense that has been submitted. It cannot be edited unless Finance returns the expense for correction.');

    expect($fuelLog->fresh()->getAttributes())->toBe($before)
        ->and(FinanceExpensePayload::sourceDigest($fuelLog->fresh()))->toBe($digest)
        ->and(p8aFinanceState($expense))->toEqual($finance)
        ->and(AuditLog::query()->where('module', 'Fuel Management')->where('action', 'Updated')->count())->toBe(0);
})->with([
    'submission ready to dispatch' => [0, null, 'ready'],
    'submission dispatching' => [0, null, 'dispatching'],
    'submission awaiting reconciliation' => [0, null, 'reconciliation_required'],
    'accepted, no status read yet' => [1, null, null],
    'accepted, SUBMITTED' => [1, 'SUBMITTED', null],
    'accepted, UNDER_REVIEW' => [1, 'UNDER_REVIEW', null],
    'accepted, APPROVED' => [1, 'APPROVED', null],
    'accepted, PAID' => [1, 'PAID', null],
    'accepted, REJECTED' => [1, 'REJECTED', null],
    'accepted, CANCELLED' => [1, 'CANCELLED', null],
    'returned correction being dispatched' => [1, 'RETURNED', 'dispatching'],
]);

it('keeps edits available before submission and marks the prepared evidence as changed', function () {
    $fuelLog = p8aFuelLog();
    $expense = p8aExpense($fuelLog);
    $prepared = $expense->currentEvidence->source_digest;

    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->putJson(route('fuel.update', $fuelLog), p8aEdit())
        ->assertSuccessful()
        ->assertJsonPath('fuelLog.cost', '1300.00');

    expect(FinanceExpensePayload::sourceDigest($fuelLog->fresh()))->not->toBe($prepared)
        ->and($expense->fresh()->currentEvidence->source_digest)->toBe($prepared)
        ->and($expense->evidenceVersions()->count())->toBe(1);
});

it('keeps edits available when Finance returned the expense for correction', function () {
    $fuelLog = p8aFuelLog();
    $expense = p8aExpense($fuelLog, 1, 'RETURNED');
    $finance = p8aFinanceState($expense);

    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->putJson(route('fuel.update', $fuelLog), p8aEdit())
        ->assertSuccessful();

    expect($fuelLog->fresh()->cost_per_liter)->toEqual('65.00')
        ->and(p8aFinanceState($expense))->toEqual($finance);
});

it('keeps edits available after Finance definitively refused the first submission', function () {
    $fuelLog = p8aFuelLog();
    $expense = p8aExpense($fuelLog, 0, null, 'failed');
    $finance = p8aFinanceState($expense);

    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->putJson(route('fuel.update', $fuelLog), p8aEdit())
        ->assertSuccessful();

    expect(p8aFinanceState($expense))->toEqual($finance);
});

it('still rejects fuel deletion for a Finance source record', function () {
    $fuelLog = p8aFuelLog();
    p8aExpense($fuelLog, 1, 'SUBMITTED');

    $this->actingAs(User::factory()->create(['role' => 'it_admin']))
        ->deleteJson(route('fuel.destroy', $fuelLog))
        ->assertStatus(403);

    expect(FuelLog::query()->whereKey($fuelLog->id)->exists())->toBeTrue();
});
