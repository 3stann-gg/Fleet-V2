<?php

use App\Models\Driver;
use App\Models\FinanceExpense;
use App\Models\FinanceExpenseEvent;
use App\Models\FinanceExpenseRequest;
use App\Models\FuelLog;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ClamAvFinanceExpenseScanner;
use App\Services\FinanceExpenseEvidenceDelivery;
use App\Services\FinanceExpenseHttpClient;
use App\Services\FinanceExpenseReceipts;
use App\Services\FinanceExpenseReceiptScanner;
use App\Services\FinanceHostResolver;
use App\Services\FinanceRequestBudget;
use App\Support\FinanceExpensePayload;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

function expenseFuel(array $attributes = []): FuelLog
{
    $vehicle = Vehicle::query()->create([
        'plate_number' => fake()->unique()->bothify('EX-####'), 'vehicle_type' => 'Service Vehicle',
        'department' => 'Logistics', 'brand' => 'Fixture', 'model' => 'Vehicle', 'capacity' => 4,
        'powertrain_type' => 'gasoline', 'fuel_type' => 'Gasoline', 'tank_capacity' => 100,
        'current_fuel' => 10, 'current_odometer' => 100, 'status' => 'Available', 'readiness_status' => 'ready',
    ]);
    $driver = Driver::query()->create([
        'first_name' => 'Fixture', 'last_name' => 'Driver', 'license_number' => fake()->unique()->bothify('EX-####'),
        'license_class' => 'Professional', 'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09170000000', 'status' => 'Available',
    ]);

    return FuelLog::query()->create(array_replace([
        'fuel_number' => fake()->unique()->bothify('EX-FUEL-####'),
        'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'fuel_amount' => '1.00',
        'cost_per_liter' => '112.00', 'cost' => '112.00', 'date' => '2026-12-01',
        'fuel_type' => 'Gasoline', 'payment_method' => 'Company Account', 'odometer' => '100.00',
    ], $attributes));
}

function expenseEvidence(array $overrides = []): array
{
    return array_replace([
        'expected_evidence_version_id' => null,
        'vendor_name' => 'Synthetic Fuel', 'vendor_tin' => '001-222-333-000',
        'vendor_branch_reference' => 'SYN-BRANCH', 'receipt_type' => 'SI', 'receipt_series' => 'A',
        'receipt_number' => '000-104', 'receipt_date' => '2026-12-01',
        'invoice_type' => 'external', 'settlement_status' => 'unpaid', 'settlement_reference' => 'SYN-UNPAID',
        'purchase_reference' => 'SYN-AUTH', 'procurement_status' => 'clear', 'procurement_reference' => 'SYN-SCREEN',
        'quantity_liters' => '1.000', 'unit_price' => '112.0000',
        'vat_treatment' => 'VATABLE', 'vatable_sales' => '100.00', 'vat_amount' => '12.00',
        'finance_fuel_type' => 'UNLEADED',
        'vat_exempt_sales' => '0.00', 'zero_rated_sales' => '0.00', 'total_amount' => '112.00',
        'receipt' => UploadedFile::fake()->image('receipt.png'),
    ], $overrides);
}

function expensePilot(User $preparer, User $validator): void
{
    config([
        'finance_expenses.preparation_enabled' => true, 'finance_expenses.instance_namespace' => 'synthetic-fleet',
        'finance_expenses.pilot_permissions' => [
            $preparer->id => ['finance_expenses.prepare', 'finance_expenses.view_status'],
            $validator->id => ['finance_expenses.validate', 'finance_expenses.view_status'],
        ],
    ]);
}

function expenseCleanScanner(): void
{
    app()->instance(FinanceExpenseReceiptScanner::class, new class implements FinanceExpenseReceiptScanner
    {
        public function isClean(string $bytes, string $mime): bool
        {
            return true;
        }
    });
}

function expenseDatabaseStorage(): void
{
    config([
        'finance_expenses.receipt_storage_driver' => 'database',
        'finance_expenses.receipt_key_version' => 'test-v1',
        'finance_expenses.receipt_keys' => ['test-v1' => base64_encode(random_bytes(32))],
    ]);
}

function expenseFixturePdf(int $size): string
{
    $start = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%";
    $end = "\n%%EOF\n";

    return $start.str_repeat('x', $size - strlen($start) - strlen($end)).$end;
}

function expenseFixtureJpeg(string $filename = 'receipt.jpg'): UploadedFile
{
    // A generated one-pixel JPEG also works on builds of GD without JPEG encoding.
    return UploadedFile::fake()->createWithContent($filename, base64_decode(
        '/9j/4AAQSkZJRgABAQEAYABgAAD//gA6Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gMQr/'
        .'2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////'
        .'////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAHwAA'
        .'AQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAk'
        .'M2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ip'
        .'qrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL'
        .'/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNE'
        .'RUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX'
        .'2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwCOiiigD//Z'
    ));
}

beforeEach(function () {
    Storage::fake('finance_receipts');
    Http::preventStrayRequests();
});

it('defaults off and remains local even with the future outbound flags and grants on', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $fuel = expenseFuel();
    $this->actingAs($manager)->get(route('fuel.finance-expense.show', $fuel))->assertForbidden();
    $this->get('/fuel')->assertOk()->assertDontSee('data-finance-expense-url', false);
    config([
        'finance_expenses.preparation_enabled' => true, 'finance_expenses.write_enabled' => true,
        'finance_expenses.status_read_enabled' => true,
        'finance_expenses.pilot_permissions' => [
            $manager->id => ['finance_expenses.view_status', 'finance_expenses.submit', 'finance_expenses.request_change'],
        ],
    ]);
    $this->get(route('fuel.finance-expense.show', $fuel))->assertOk()->assertDontSee('Confirm submission');
    $this->postJson(route('fuel.finance-expense.operation', [$fuel, 'submit']), ['confirm' => true, 'revision' => 1, 'evidence_version_id' => 1])->assertForbidden();
    $this->postJson(route('fuel.finance-expense.operation', [$fuel, 'cancel']), ['confirm' => true, 'revision' => 1, 'reason' => 'Fixture'])->assertForbidden();
    $this->assertDatabaseCount('finance_expense_requests', 0);
    Http::assertNothingSent();
});

it('keeps explicit roles and the underlying fuel record access separate', function () {
    $fuel = expenseFuel();
    $driver = User::factory()->create(['role' => 'driver']);
    $preparer = User::factory()->create(['role' => 'maintenance']);
    expensePilot($preparer, $driver);
    $this->actingAs($driver)->get(route('fuel.finance-expense.show', $fuel))->assertForbidden();
    $this->actingAs($preparer)->postJson(route('fuel.finance-expense.validate', $fuel), ['evidence_version_id' => 1])->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->post(route('fuel.finance-expense.store', $fuel), expenseEvidence())->assertForbidden();
});

it('keeps scanned evidence and snapshots private, immutable and tied to the authenticated actors', function () {
    $fuel = expenseFuel();
    $preparer = User::factory()->create(['role' => 'maintenance']);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expensePilot($preparer, $validator);
    expenseCleanScanner();

    $file = UploadedFile::fake()->image('evidence.png');
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence([
        'receipt' => $file, 'validated_by' => 999, 'prepared_by' => 999, 'submitted_by' => 999,
    ]))->assertOk();
    $expense = FinanceExpense::query()->sole();
    $version = $expense->currentEvidence;
    expect($expense->fleet_transaction_id)->toBe('FLEET-SYNTHETIC-FLEET-FUEL-'.str_pad((string) $fuel->id, 6, '0', STR_PAD_LEFT))
        ->and($version->prepared_by)->toBe($preparer->id)
        ->and($version->details['normalized_tin'])->toBe('00122233300000')
        ->and($version->details['normalized_receipt'])->toBe('A000104')
        ->and($version->receipt_sha256)->toBe(hash('sha256', $file->get()))
        ->and(Storage::disk('finance_receipts')->get($version->receipt_path))->toBe($file->get());
    expect(DB::table('finance_expense_evidence_versions')->value('details'))->not->toContain('001-222-333-000');
    expect(fn () => $version->update(['scan_state' => 'quarantined']))->toThrow(LogicException::class);

    $download = route('fuel.finance-expense.download', [$fuel, 1]);
    $this->get($download)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get('/storage/'.$version->receipt_path)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))->get($download)->assertForbidden();

    $this->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $fuel), ['evidence_version_id' => $version->id, 'validated_by' => 999])->assertOk();
    $snapshot = FinanceExpenseRequest::query()->sole();
    expect($snapshot->validated_by)->toBe($validator->id)
        ->and($snapshot->hasDistinctSubmitter($validator))->toBeFalse()
        ->and($snapshot->hasDistinctSubmitter($preparer))->toBeTrue()
        ->and($snapshot->snapshot['odometer_reading'])->toBe('100')
        ->and($snapshot->snapshot['fuel_type'])->toBe('UNLEADED')
        ->and($snapshot->snapshot['validated_at'])->toEndWith('+00:00')
        ->and($snapshot->snapshot['submitted_by'])->toBeNull()
        ->and($snapshot->snapshot['evidence']['url'])->toBeNull()
        ->and($snapshot->payload_sha256)->toBe(FinanceExpensePayload::digest($snapshot->snapshot));
    expect(fn () => $snapshot->delete())->toThrow(LogicException::class);
    $this->get(route('fuel.finance-expense.show', $fuel))->assertOk()->assertSee('Fleet validation completed');

    $fuel->update(['receipt_number' => 'Changed operational reference']);
    $this->get(route('fuel.finance-expense.show', $fuel))->assertSee('The fuel record changed.')->assertDontSee('Fleet validation completed');
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence())->assertUnprocessable();
    $this->post(route('fuel.finance-expense.store', $fuel), expenseEvidence(['expected_evidence_version_id' => $version->id]))->assertOk();
    $this->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $fuel), ['evidence_version_id' => $version->id])->assertUnprocessable();
    expect($expense->evidenceVersions()->count())->toBe(2);
    $fuel->delete();
    $this->assertDatabaseCount('finance_expense_requests', 1);
    $this->assertDatabaseCount('finance_expense_events', 3);
    Http::assertNothingSent();
});

it('quarantines receipts when no scanner is bound and cannot validate or download them', function () {
    $fuel = expenseFuel();
    $preparer = User::factory()->create(['role' => 'maintenance']);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expensePilot($preparer, $validator);
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence())->assertOk();
    $version = FinanceExpense::query()->sole()->currentEvidence;
    expect($version->scan_state)->toBe('quarantined');
    $this->actingAs($validator)->get(route('fuel.finance-expense.download', [$fuel, 1]))->assertNotFound();
    $this->postJson(route('fuel.finance-expense.validate', $fuel), ['evidence_version_id' => $version->id])->assertUnprocessable();
    $this->assertDatabaseCount('finance_expense_requests', 0);
});

it('uses a unique normalized document claim across different source transactions and removes the failed upload', function () {
    $preparer = User::factory()->create(['role' => 'maintenance']);
    expensePilot($preparer, User::factory()->create(['role' => 'fleet_manager']));
    $first = expenseFuel();
    $second = expenseFuel();
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $first), expenseEvidence())->assertOk();
    $this->post(route('fuel.finance-expense.store', $second), expenseEvidence([
        'vendor_tin' => '001-222-333-00000', 'receipt_series' => null, 'receipt_number' => 'a 000104',
        'receipt' => expenseFixtureJpeg('another-scan.jpg'),
    ]))->assertUnprocessable()->assertJsonValidationErrors('receipt');
    $this->assertDatabaseCount('finance_expenses', 1);
    expect(Storage::disk('finance_receipts')->allFiles())->toHaveCount(1);
});

it('validates file type, content and size without persisting rejected uploads', function () {
    $preparer = User::factory()->create(['role' => 'maintenance']);
    expensePilot($preparer, User::factory()->create(['role' => 'fleet_manager']));
    $fuel = expenseFuel();

    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence([
        'receipt' => UploadedFile::fake()->createWithContent('receipt.jpg', 'plain text'),
    ]))->assertUnprocessable();
    $this->post(route('fuel.finance-expense.store', $fuel), expenseEvidence([
        'receipt' => UploadedFile::fake()->image('oversized.png')->size(10241),
    ]))->assertUnprocessable();
    $this->post(route('fuel.finance-expense.store', $fuel), expenseEvidence([
        'receipt' => UploadedFile::fake()->createWithContent('active.pdf', "%PDF-1.4\n<< /OpenAction 1 0 R >>\n%%EOF\n"),
    ]))->assertUnprocessable();
    Storage::disk('finance_receipts')->assertDirectoryEmpty('/');
    $this->assertDatabaseCount('finance_expenses', 0);
});

it('accepts structurally valid jpeg png and pdf into private quarantine', function () {
    $receipts = app(FinanceExpenseReceipts::class);
    foreach ([
        expenseFixtureJpeg(), UploadedFile::fake()->image('receipt.png'),
        UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"),
    ] as $file) {
        $stored = $receipts->store($file);
        expect($stored['scan_state'])->toBe('quarantined')
            ->and($stored['receipt_sha256'])->toBe(hash('sha256', $file->get()));
    }
});

it('rejects client paths and protects the financial validation boundary', function () {
    $fixture = UploadedFile::fake()->image('receipt.png');
    $traversal = new UploadedFile($fixture->getPathname(), '../receipt.png', 'image/png', null, true);
    expect(fn () => app(FinanceExpenseReceipts::class)->store($traversal))->toThrow(ValidationException::class);

    $fuel = expenseFuel(['payment_method' => 'Fleet Card']);
    $preparer = User::factory()->create(['role' => 'maintenance']);
    expensePilot($preparer, $preparer);
    config(['finance_expenses.pilot_permissions' => [
        $preparer->id => ['finance_expenses.prepare', 'finance_expenses.validate', 'finance_expenses.view_status'],
    ]]);
    expenseCleanScanner();
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence([
        'settlement_status' => 'partial', 'procurement_status' => 'linked',
    ]))->assertOk();
    $version = FinanceExpense::query()->sole()->currentEvidence;
    $this->get(route('fuel.finance-expense.show', $fuel))
        ->assertSee('The pilot requires a Company Account transaction')->assertSee('Document that the invoice is unpaid.');
    $this->postJson(route('fuel.finance-expense.validate', $fuel), ['evidence_version_id' => $version->id])->assertForbidden();
});

it('rejects noncompliant receipt fields before creating a claim', function () {
    $preparer = User::factory()->create(['role' => 'maintenance']);
    expensePilot($preparer, User::factory()->create(['role' => 'fleet_manager']));
    $fuel = expenseFuel();
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence([
        'vendor_name' => str_repeat('V', 151), 'vendor_tin' => '001-222-333',
        'notes' => str_repeat('N', 501), 'payment_reference' => str_repeat('P', 101),
        'receipt_date' => now('Asia/Manila')->addDay()->toDateString(),
        'finance_fuel_type' => 'GASOLINE',
    ]))->assertUnprocessable()->assertJsonValidationErrors([
        'vendor_name', 'vendor_tin', 'notes', 'payment_reference', 'receipt_date', 'finance_fuel_type',
    ]);
    $this->post(route('fuel.finance-expense.store', $fuel), expenseEvidence([
        'receipt_series' => 'AB', 'receipt_number' => str_repeat('1', 49),
    ]))->assertUnprocessable();
    $this->assertDatabaseCount('finance_expenses', 0);
    Storage::disk('finance_receipts')->assertDirectoryEmpty('/');
});

it('quarantines receipts on scanner timeout or nonclean result', function (bool $timeout) {
    app()->instance(FinanceExpenseReceiptScanner::class, new class($timeout) implements FinanceExpenseReceiptScanner
    {
        public function __construct(private readonly bool $timeout) {}

        public function isClean(string $bytes, string $mime): bool
        {
            if ($this->timeout) {
                throw new RuntimeException('Synthetic scanner timeout');
            }

            return false;
        }
    });
    $receipt = app(FinanceExpenseReceipts::class)->store(UploadedFile::fake()->image('receipt.png'));
    expect($receipt['scan_state'])->toBe('quarantined');
})->with([true, false]);

it('fails closed on tampered receipt bytes and checks local card receipt matches', function () {
    $preparer = User::factory()->create(['role' => 'maintenance']);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expensePilot($preparer, $validator);
    expenseCleanScanner();
    $fuel = expenseFuel();
    expenseFuel(['payment_method' => 'Fleet Card', 'receipt_number' => 'a-000 104']);
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence())->assertOk();
    $version = FinanceExpense::query()->sole()->currentEvidence;
    Storage::disk('finance_receipts')->put($version->receipt_path, 'changed receipt');
    $this->get(route('fuel.finance-expense.download', [$fuel, 1]))->assertNotFound();
    $this->actingAs($validator)->get(route('fuel.finance-expense.show', $fuel))
        ->assertSee('no longer matches its checksum')->assertSee('conflicting payment classification')
        ->assertDontSee('Download private receipt');
    $this->postJson(route('fuel.finance-expense.validate', $fuel), ['evidence_version_id' => $version->id])->assertUnprocessable();
    $this->assertDatabaseCount('finance_expense_requests', 0);
});

it('upgrades and rolls back the Phase 10D schema while preserving original snapshots', function () {
    $workflowMigration = require database_path('migrations/2026_12_06_235000_activate_finance_expense_workflow_schema.php');
    $workflowMigration->down();
    $migration = require database_path('migrations/2026_12_06_222012_harden_finance_expense_contract.php');
    $migration->down();
    try {
        $expense = FinanceExpense::query()->create([
            'source_fuel_log_id' => 444, 'fuel_number' => 'LEGACY-444', 'instance_namespace' => 'synthetic-fleet',
            'fleet_transaction_id' => 'fleet:synthetic-fleet:fuel-log:444',
            'document_claim' => hash('sha256', 'legacy'), 'cost_center_code' => 'FLEET-01', 'budget_category' => 'Fuel',
        ]);
        $version = $expense->evidenceVersions()->create([
            'version' => 1, 'details' => [
                'vendor_tin' => '000-123-456-001', 'receipt_number' => '123', 'receipt_type' => 'SI',
            ], 'source_digest' => hash('sha256', 'source'), 'receipt_path' => 'historical',
            'receipt_sha256' => hash('sha256', 'receipt'), 'receipt_mime' => 'image/png',
            'receipt_size' => 10, 'scan_state' => 'quarantined', 'prepared_by' => 1,
        ]);
        $original = ['fleet_transaction_id' => $expense->fleet_transaction_id];
        $snapshot = $expense->requests()->create([
            'finance_expense_evidence_version_id' => $version->id, 'revision' => 1,
            'snapshot' => $original, 'payload_sha256' => FinanceExpensePayload::digest($original),
            'validated_by' => 2, 'validated_at' => now(),
        ]);
    } finally {
        $migration->up();
    }
    expect($expense->fresh()->fleet_transaction_id)->toBe('FLEET-SYNTHETIC-FLEET-FUEL-000444')
        ->and($expense->fresh()->legacy_fleet_transaction_id)->toBe($original['fleet_transaction_id'])
        ->and($snapshot->fresh()->snapshot)->toBe($original)
        ->and($snapshot->fresh()->contract_version)->toBe(1)
        ->and($expense->fresh()->canonical_document_claim)->not->toBeNull();
    $migration->down();
    expect($expense->fresh()->fleet_transaction_id)->toBe($original['fleet_transaction_id']);
    $migration->up();
    $workflowMigration->up();
    expect(DB::table('finance_expense_receipt_claims')->where('finance_expense_id', $expense->id)->value('document_key'))
        ->toBe($expense->fresh()->canonical_document_claim);
});

function expenseProviderPilot(User $preparer, User $validator): void
{
    expensePilot($preparer, $validator);
    expenseCleanScanner();
    config([
        'finance_expenses.write_enabled' => true, 'finance_expenses.status_read_enabled' => true,
        'finance_expenses.readiness_verified' => true, 'finance_expenses.evidence_delivery_enabled' => true,
        'finance_expenses.api_base_url' => 'https://'.FinanceExpenseHttpClient::HOST,
        'finance_expenses.api_key' => 'synthetic-expense-credential',
        'finance_expenses.pilot_permissions.'.$preparer->id => [
            'finance_expenses.prepare', 'finance_expenses.view_status', 'finance_expenses.submit',
            'finance_expenses.request_change', 'finance_expenses.synchronize',
        ],
    ]);
    app()->instance(FinanceHostResolver::class, new class extends FinanceHostResolver
    {
        public function addresses(string $host): array
        {
            expect($host)->toBe(FinanceExpenseHttpClient::HOST);

            return ['1.1.1.1'];
        }
    });
}

function expenseProviderJson(array $wire, array $history = [], array $priorRevisions = [], array $overrides = []): array
{
    $revision = $wire['revision'];
    $at = '2026-12-06T01:01:02.123Z';
    if ($history === []) {
        $history[] = ['sequence' => 1, 'status' => 'SUBMITTED', 'revision' => $revision,
            'at' => $at, 'by' => 'FLEET_API', 'remarks' => null];
    }
    $status = end($history)['status'];
    $revisions = [...$priorRevisions, ['revision' => $revision, 'status' => 'CURRENT', 'accepted_at' => end($history)['at'],
        'payload_fingerprint' => hash('sha256', 'finance-'.$revision), 'evidence_sha256' => $wire['evidence']['sha256']]];

    return ['data' => array_replace([
        'fleet_transaction_id' => $wire['fleet_transaction_id'], 'finance_reference' => 'FX-2026-000045',
        'cost_center_code' => 'FLEET-01', 'current_revision' => $revision, 'total_amount' => $wire['total_amount'],
        'status' => $status, 'journal_entry_number' => null, 'voucher_number' => null, 'payment_reference' => null,
        'paid_at' => null, 'review_remarks' => null, 'rejection_reason' => null, 'cancellation_reason' => null,
        'created_at' => $at, 'updated_at' => end($history)['at'], 'revisions' => $revisions, 'status_history' => $history,
    ], $overrides)];
}

function expenseProviderOperation(FuelLog $fuel, string $action): string
{
    return route('fuel.finance-expense.operation', [$fuel, $action]);
}

function expenseProviderFixture(TestCase $test, ?UploadedFile $receipt = null, bool $inline = false, string $preparerRole = 'maintenance'): array
{
    $preparer = User::factory()->create(['role' => $preparerRole]);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expenseProviderPilot($preparer, $validator);
    if ($preparerRole === 'dispatcher') {
        config([
            'finance_expenses.pilot_permissions' => [
                $validator->id => [
                    'finance_expenses.validate',
                    'finance_expenses.view_status',
                ],
                $preparer->id => [
                    'finance_expenses.prepare',
                    'finance_expenses.submit',
                    'finance_expenses.view_status',
                    'finance_expenses.request_change',
                ],
            ],
        ]);
    }
    if ($inline) {
        expenseDatabaseStorage();
        config(['finance_expenses.inline_receipts_enabled' => true, 'finance_expenses.capstone_document_policy' => 'synthetic']);
        app()->forgetInstance(FinanceExpenseReceiptScanner::class);
    }
    $acknowledgement = $inline ? ['capstone_policy_acknowledged' => true] : [];
    $fuel = expenseFuel();
    $test->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel),
        expenseEvidence($acknowledgement + ($receipt ? ['receipt' => $receipt] : [])))->assertOk();
    $expense = FinanceExpense::query()->where('source_fuel_log_id', $fuel->id)->sole();
    $confirmation = ['confirm' => true, 'evidence_version_id' => $expense->currentEvidence->id, 'revision' => 1];
    $test->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $fuel), $confirmation + $acknowledgement)->assertOk();

    return [$preparer, $validator, $fuel, $expense, $confirmation];
}

it('dispatches the approved expense and serves only the signed immutable evidence', function (bool $database) {
    $pdf = null;
    if ($database) {
        expenseDatabaseStorage();
        $pdf = expenseFixturePdf(10_000_000);
    }
    [$actor, $validator, $fuel, $expense, $confirmation] = expenseProviderFixture($this,
        $pdf !== null ? UploadedFile::fake()->createWithContent('limit.pdf', $pdf) : null);
    $wire = null;
    Http::fake(function (Request $request) use (&$wire, $actor, $validator, $expense) {
        $wire = $request->data();
        expect($request->url())->toBe('https://'.FinanceExpenseHttpClient::HOST.'/api/v1/integrations/fleet/expenses')
            ->and($request->method())->toBe('POST')->and($request->header('X-API-Key'))->toBe(['synthetic-expense-credential'])
            ->and($wire['cost_center_code'])->toBe('FLEET-01')->and($wire['budget_category'])->toBe('Fuel')
            ->and($wire['payment_method'])->toBe('VENDOR_CREDIT')->and($wire['revision'])->toBe(1)
            ->and($wire['vendor_tin'])->toBe('00122233300000')->and($wire['receipt_number'])->toBe('A000-104')
            ->and($wire['quantity_liters'])->toBe('1.000')->and($wire['unit_price'])->toBe('112.0000')
            ->and($wire['total_amount'])->toBe('112.00')->and($wire['odometer_reading'])->toBe('100')
            ->and($wire['submitted_by'])->toBe((string) $actor->id)->and($wire['validated_by'])->toBe((string) $validator->id)
            ->and($wire['evidence']['sha256'])->toBe($expense->currentEvidence->receipt_sha256);
        expect(parse_url($wire['evidence']['url'], PHP_URL_HOST))->toBe('fleet.djnrmhs.com');
        parse_str(parse_url($wire['evidence']['url'], PHP_URL_QUERY), $query);
        expect((int) $query['expires'] - now()->timestamp)->toBeBetween(1798, 1800);

        return Http::response(expenseProviderJson($wire) + ['duplicate' => false], 201);
    });
    $this->actingAs($actor)->get(route('fuel.finance-expense.show', $fuel))->assertSee('Confirm submission')->assertDontSee('signature=');
    $this->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk()->assertDontSee('signature=');
    $this->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertUnprocessable();
    Http::assertSentCount(1);
    $operation = $expense->operations()->sole();
    expect($operation->state)->toBe('accepted')->and($operation->attempts)->toBe(1)
        ->and($operation->payload['evidence'])->not->toHaveKey('url')
        ->and($operation->semantic_digest)->toBe(FinanceExpensePayload::semanticDigest($wire))
        ->and($expense->fresh()->provider_observation['status'])->toBe('SUBMITTED');
    expect(fn () => $operation->update(['actor_id' => $validator->id]))->toThrow(LogicException::class);
    $this->get(route('fuel.finance-expense.show', $fuel))->assertSee('FX-2026-000045')->assertDontSee('signature=');
    auth()->logout();
    $download = $this->get($wire['evidence']['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(hash('sha256', $download->getContent()))->toBe($wire['evidence']['sha256']);
    expect($download->headers->get('Cache-Control'))->toContain('no-store');
    if ($database) {
        expect($download->getContent() === $pdf)->toBeTrue();
        $download->assertHeader('Content-Length', '10000000');
        $this->assertDatabaseCount('finance_expense_receipt_objects', 10);
    }
    foreach ([str_replace('https:', 'http:', $wire['evidence']['url']),
        str_replace('fleet.djnrmhs.com', 'unapproved.example', $wire['evidence']['url']),
        $wire['evidence']['url'].'&extra=1', $wire['evidence']['url'].'0',
        'https://fleet.djnrmhs.com/api/v1/integrations/finance/evidence/invalid-id'] as $url) {
        expect($this->get($url)->assertNotFound()->headers->get('Cache-Control'))->toContain('no-store');
    }
    config(['finance_expenses.evidence_delivery_enabled' => false]);
    $this->get($wire['evidence']['url'])->assertNotFound();
    config(['finance_expenses.evidence_delivery_enabled' => true]);
    $this->travel(31)->minutes();
    $this->get($wire['evidence']['url'])->assertNotFound();
    $this->travelBack();
    if ($database) {
        DB::table('finance_expense_receipt_objects')->where('chunk_index', 9)->delete();
    } else {
        Storage::disk('finance_receipts')->put($expense->currentEvidence->receipt_path, 'corrupt');
    }
    $this->get($wire['evidence']['url'])->assertNotFound();
})->with(['local' => [false], 'database, exact 10 million bytes' => [true]]);

it('keeps database receipt history private without duplicating unchanged objects', function () {
    expenseDatabaseStorage();
    expenseCleanScanner();
    $actor = User::factory()->create(['role' => 'maintenance']);
    expensePilot($actor, User::factory()->create(['role' => 'fleet_manager']));
    $fuel = expenseFuel();
    $store = route('fuel.finance-expense.store', $fuel);
    $driver = $this->actingAs($actor);
    $previous = null;
    foreach (['jpg', 'png', 'pdf'] as $format) {
        $file = match ($format) {
            'jpg' => expenseFixtureJpeg(),
            'pdf' => UploadedFile::fake()->createWithContent('receipt.pdf', expenseFixturePdf(2048)),
            'png' => UploadedFile::fake()->image('receipt.png'),
        };
        $driver->post($store, expenseEvidence(['receipt' => $file, 'expected_evidence_version_id' => $previous?->id]))->assertOk();
        $previous = FinanceExpense::query()->sole()->currentEvidence;
        $response = $driver->get(route('fuel.finance-expense.download', [$fuel, $previous->version]))->assertOk();
        expect($response->getContent() === $file->get())->toBeTrue();
        $chunk = DB::table('finance_expense_receipt_objects')->where('evidence_version_id', $previous->id)->first();
        expect(strlen($chunk->encrypted_chunk))->toBe($previous->receipt_size + 28)
            ->and($chunk->encrypted_chunk)->not->toContain(substr($file->get(), 0, 16));
    }

    $driver->post($store, expenseEvidence(['receipt' => null, 'expected_evidence_version_id' => $previous->id]))->assertOk();
    $expense = FinanceExpense::query()->sole();
    expect($expense->currentEvidence->receipt_path)->toBe($previous->receipt_path);
    $this->assertDatabaseCount('finance_expense_receipt_objects', 3);
    $older = $expense->evidenceVersions()->where('version', 1)->firstOrFail();
    $driver->get(route('fuel.finance-expense.download', [$fuel, 1]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $driver->get(route('fuel.finance-expense.download', [$fuel, 4]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(fn () => $older->delete())->toThrow(LogicException::class);
    expect(fn () => (require database_path('migrations/2026_12_07_182446_create_finance_expense_receipt_objects_table.php'))->down())
        ->toThrow(RuntimeException::class, 'Cannot roll back');
    $this->actingAs(User::factory()->create(['role' => 'maintenance']))
        ->get(route('fuel.finance-expense.download', [$fuel, 4]))->assertForbidden();
    Storage::disk('finance_receipts')->assertDirectoryEmpty('/');
});

it('fails closed on corrupt database evidence, invalid keys and cross-expense object references', function () {
    expenseDatabaseStorage();
    expenseCleanScanner();
    $actor = User::factory()->create(['role' => 'maintenance']);
    expensePilot($actor, User::factory()->create(['role' => 'fleet_manager']));
    $fuel = expenseFuel();
    $file = UploadedFile::fake()->image('receipt.png');
    $this->actingAs($actor)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence(['receipt' => $file]))->assertOk();
    $version = FinanceExpense::query()->sole()->currentEvidence;
    $receipt = app(FinanceExpenseReceipts::class);
    $keys = config('finance_expenses.receipt_keys');
    $download = route('fuel.finance-expense.download', [$fuel, 1]);
    $this->get($download)->assertOk();

    foreach ([[], ['test-v1' => 'invalid'], ['test-v1' => base64_encode(random_bytes(32))]] as $badKeys) {
        config(['finance_expenses.receipt_keys' => $badKeys]);
        $this->get($download)->assertNotFound();
    }
    config(['finance_expenses.receipt_keys' => $keys + ['test-v2' => base64_encode(random_bytes(32))],
        'finance_expenses.receipt_key_version' => 'test-v2']);
    $this->get($download)->assertOk();

    $copied = clone $version;
    $copied->finance_expense_id += 100;
    expect($receipt->verifiedBytes($copied))->toBeNull();
    $copied = clone $version;
    $copied->receipt_sha256 = hash('sha256', 'wrong bytes');
    expect($receipt->verifiedBytes($copied))->toBeNull();

    $query = DB::table('finance_expense_receipt_objects');
    $chunk = $query->value('encrypted_chunk');
    $chunk[0] = $chunk[0] ^ "\x01";
    // A same-named local file must never satisfy the database object.
    Storage::disk('finance_receipts')->put($version->receipt_path, $file->get());
    $query->update(['encrypted_chunk' => $chunk]);
    $this->get($download)->assertNotFound();
    config(['finance_expenses.receipt_storage_driver' => 'local']);
    $this->get($download)->assertNotFound();
});

it('rolls back encrypted chunks and evidence together after an interrupted preparation', function () {
    expenseDatabaseStorage();
    expenseCleanScanner();
    $actor = User::factory()->create(['role' => 'maintenance']);
    expensePilot($actor, User::factory()->create(['role' => 'fleet_manager']));
    $fuel = expenseFuel();
    FinanceExpenseEvent::creating(function () {
        expect(DB::table('finance_expense_receipt_objects')->count())->toBe(2);
        throw new RuntimeException('Synthetic interruption after database receipt write.');
    });
    $fixture = UploadedFile::fake()->createWithContent('rollback.pdf', expenseFixturePdf(1_200_000));
    $this->withoutExceptionHandling()->actingAs($actor);
    expect(fn () => $this->post(route('fuel.finance-expense.store', $fuel), expenseEvidence(['receipt' => $fixture])))
        ->toThrow(RuntimeException::class, 'Synthetic interruption');
    $this->assertDatabaseCount('finance_expense_receipt_objects', 0);
    $this->assertDatabaseCount('finance_expense_evidence_versions', 0);
    $this->assertDatabaseCount('finance_expense_receipt_claims', 0);
    $this->assertDatabaseCount('finance_expenses', 0);
    Storage::disk('finance_receipts')->assertDirectoryEmpty('/');
});

it('caps database receipts and enforces quarantine and readiness without falling back', function () {
    expenseDatabaseStorage();
    $actor = User::factory()->create(['role' => 'maintenance']);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expensePilot($actor, $validator);
    $fuel = expenseFuel();
    $store = route('fuel.finance-expense.store', $fuel);
    $this->actingAs($actor)->post($store, expenseEvidence([
        'receipt' => UploadedFile::fake()->createWithContent('oversize.pdf', expenseFixturePdf(10_000_001)),
    ]))->assertUnprocessable()->assertJsonValidationErrors('receipt');
    $this->assertDatabaseCount('finance_expense_receipt_objects', 0);
    $this->post($store, expenseEvidence())->assertOk();
    $version = FinanceExpense::query()->sole()->currentEvidence;
    expect($version->scan_state)->toBe('quarantined');
    expenseCleanScanner();
    $this->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $fuel), ['evidence_version_id' => $version->id])->assertUnprocessable();
    $this->get(route('fuel.finance-expense.download', [$fuel, 1]))->assertNotFound();
    config(['finance_expenses.receipt_keys' => []]);
    $this->actingAs($actor)->post($store, expenseEvidence(['expected_evidence_version_id' => $version->id]))->assertServerError();
    $this->assertDatabaseCount('finance_expense_receipt_objects', 1);
    Storage::disk('finance_receipts')->assertDirectoryEmpty('/');
});

it('resends only after authoritative absence using immutable semantics and a new signed URL', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    $wire = [];
    Http::fake(function (Request $request) use (&$wire) {
        if ($request->method() === 'GET') {
            return Http::response(['error' => 'NOT_FOUND', 'message' => 'Fixture absent.'], 404);
        }
        $wire[] = $request->data();
        if (count($wire) === 1) {
            return Create::rejectionFor(new ConnectionException('fixture timeout'));
        }

        return Http::response(expenseProviderJson($request->data()) + ['duplicate' => true]);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    expect($expense->operations()->sole()->state)->toBe('reconciliation_required');
    $this->travel(6)->seconds();
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true])->assertOk();
    expect(count($wire))->toBe(2)->and($wire[0]['evidence']['url'])->not->toBe($wire[1]['evidence']['url'])
        ->and(FinanceExpensePayload::semanticDigest($wire[0]))->toBe(FinanceExpensePayload::semanticDigest($wire[1]))
        ->and($expense->operations()->sole()->attempts)->toBe(2)->and($expense->fresh()->accepted_revision)->toBe(1);
});

it('sends exactly 5 MiB inline as standard padded Base64 without retaining receipt contents', function () {
    $pdf = expenseFixturePdf(5_242_880);
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this,
        UploadedFile::fake()->createWithContent('boundary.pdf', $pdf), inline: true);
    $version = $expense->currentEvidence;
    expect($version->scan_state)->toBe('unscanned')
        ->and($version->details['capstone_policy_acknowledged'])->toBeTrue()
        ->and($expense->requests()->sole()->snapshot['evidence'])->toHaveKeys(['sha256', 'file_name'])
        ->not->toHaveKey('content_base64');

    $this->actingAs($actor)->get(route('fuel.finance-expense.show', $fuel))
        ->assertSee('Antivirus scanning was not performed')->assertSee('5,242,880 bytes')->assertSee('1–2 MB')
        ->assertSee('Stored file checksum verified')->assertDontSee('Antivirus scan passed');
    $download = $this->get(route('fuel.finance-expense.download', [$fuel, 1]))->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'");
    expect($download->getContent() === $pdf)->toBeTrue();
    unset($download);
    $this->actingAs(User::factory()->create(['role' => 'driver']))
        ->get(route('fuel.finance-expense.download', [$fuel, 1]))->assertForbidden();

    $wireDigest = null;
    Http::fake(function (Request $request) use ($pdf, &$wireDigest) {
        $wire = $request->data();
        $encoded = $wire['evidence']['content_base64'];
        expect($request->method())->toBe('POST')
            ->and($request->header('Content-Type'))->toBe(['application/json'])
            ->and($request->header('X-API-Key'))->toBe(['synthetic-expense-credential'])
            ->and($wire['evidence'])->not->toHaveKey('url')
            ->and(strlen($encoded))->toBe(6_990_508)
            ->and(str_ends_with($encoded, '='))->toBeTrue()
            ->and($encoded === base64_encode($pdf))->toBeTrue()
            ->and(base64_decode($encoded, true) === $pdf)->toBeTrue()
            ->and(strlen($request->body()))->toBeLessThanOrEqual(7_500_000);
        $wireDigest = hash('sha256', $request->body());
        if (getenv('FLEET_INLINE_TEST_RESOURCE_REPORT') === '1') {
            fwrite(STDERR, sprintf("Inline fixture JSON bytes %d; PHP peak bytes %d\n", strlen($request->body()), memory_get_peak_usage(true)));
        }

        return Http::response(expenseProviderJson($wire) + ['duplicate' => true], 200);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk()->assertDontSee('content_base64');
    $operation = $expense->operations()->sole();
    expect($operation->state)->toBe('accepted')->and($operation->payload['evidence'])->not->toHaveKey('url')
        ->not->toHaveKey('content_base64');
    $transportVariant = $operation->payload;
    $transportVariant['evidence']['content_base64'] = 'Synthetic transport-only value';
    expect(FinanceExpensePayload::semanticDigest($transportVariant))->toBe($operation->semantic_digest);
    $transportVariant['evidence']['sha256'] = hash('sha256', 'Different synthetic evidence');
    expect(FinanceExpensePayload::semanticDigest($transportVariant))->not->toBe($operation->semantic_digest);
    expect($expense->events()->where('type', 'dispatch_started')->sole()->wire_digest)->toBe($wireDigest);
    expect(app(FinanceExpenseEvidenceDelivery::class)->enabled())->toBeFalse();
    Storage::disk('finance_receipts')->assertDirectoryEmpty('/');
    Http::assertSentCount(1);
});

it('hands off immutable evidence to a Dispatcher for independent Fleet Manager validation and manual submission', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $fuel = expenseFuel();
    expenseDatabaseStorage();
    expenseProviderPilot($dispatcher, $manager);
    app()->forgetInstance(FinanceExpenseReceiptScanner::class);
    config([
        'finance_expenses.inline_receipts_enabled' => true, 'finance_expenses.capstone_document_policy' => 'synthetic',
        'finance_expenses.pilot_permissions.'.$manager->id => [
            'finance_expenses.prepare', 'finance_expenses.validate', 'finance_expenses.view_status',
        ],
    ]);
    $store = route('fuel.finance-expense.store', $fuel);
    $validate = route('fuel.finance-expense.validate', $fuel);
    $ack = ['capstone_policy_acknowledged' => true];
    $this->actingAs($manager)->post($store, expenseEvidence($ack))->assertOk();
    $expense = FinanceExpense::query()->sole();
    $original = $expense->currentEvidence;
    $originalAttributes = $original->getRawOriginal();
    $this->postJson($validate, $ack + ['evidence_version_id' => $original->id])->assertForbidden();
    config(['finance_expenses.pilot_permissions.'.$manager->id => ['finance_expenses.validate', 'finance_expenses.view_status']]);

    $this->actingAs($dispatcher)->get(route('fuel.finance-expense.show', $fuel))->assertOk();
    $this->post($store, expenseEvidence($ack + ['expected_evidence_version_id' => $original->id, 'receipt' => null]))->assertOk();
    $version = $expense->fresh()->currentEvidence;
    expect($version->prepared_by)->toBe($dispatcher->id)
        ->and($version->receipt_sha256)->toBe($original->receipt_sha256)
        ->and($version->receipt_path)->toBe($original->receipt_path)
        ->and($original->fresh()->getRawOriginal())->toBe($originalAttributes);
    $this->assertDatabaseCount('finance_expense_receipt_objects', 1);
    $this->assertDatabaseCount('finance_expense_receipt_claims', 1);
    $this->assertDatabaseCount('finance_expenses', 1);
    $this->assertDatabaseCount('fuel_logs', 1);
    $this->postJson($validate, $ack + ['evidence_version_id' => $version->id])->assertForbidden();

    $confirm = ['confirm' => true, 'evidence_version_id' => $version->id, 'revision' => 1];
    $submit = expenseProviderOperation($fuel, 'submit');
    $this->actingAs($manager)->postJson($validate, $ack + ['evidence_version_id' => $version->id])->assertOk();
    $this->postJson($submit, $confirm)->assertForbidden();
    Http::assertNothingSent();
    Http::fake(function (Request $request) use ($expense, $original, $dispatcher, $manager) {
        $wire = $request->data();
        expect($request->method())->toBe('POST')
            ->and($wire['fleet_transaction_id'])->toBe($expense->fleet_transaction_id)
            ->and($wire['submitted_by'])->toBe((string) $dispatcher->id)
            ->and($wire['validated_by'])->toBe((string) $manager->id)
            ->and($wire['evidence']['sha256'])->toBe($original->receipt_sha256)
            ->and(hash('sha256', base64_decode($wire['evidence']['content_base64'], true)))->toBe($original->receipt_sha256);

        return Http::response(expenseProviderJson($wire) + ['duplicate' => false], 201);
    });
    $this->actingAs($dispatcher)->postJson($submit, $confirm)->assertOk();
    expect($expense->fresh()->provider_observation['status'])->toBe('SUBMITTED');
    Http::assertSentCount(1);
});

it('requires capstone acknowledgements and rejects oversized or spoofed inline uploads', function () {
    expenseDatabaseStorage();
    $actor = User::factory()->create(['role' => 'maintenance']);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expenseProviderPilot($actor, $validator);
    app()->forgetInstance(FinanceExpenseReceiptScanner::class);
    config(['finance_expenses.inline_receipts_enabled' => true, 'finance_expenses.capstone_document_policy' => 'synthetic']);
    $fuel = expenseFuel();
    $store = route('fuel.finance-expense.store', $fuel);
    $ack = ['capstone_policy_acknowledged' => true];
    $this->actingAs($actor)->post($store, expenseEvidence())->assertUnprocessable()->assertJsonValidationErrors('capstone_policy_acknowledged');
    foreach ([
        UploadedFile::fake()->createWithContent('oversized.pdf', expenseFixturePdf(5_242_881)),
        UploadedFile::fake()->createWithContent('heic.jpg', "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00heicmif1"),
        UploadedFile::fake()->createWithContent('malformed.pdf', "%PDF-malformed\n%%EOF\n"),
    ] as $file) {
        $this->post($store, expenseEvidence($ack + ['receipt' => $file]))->assertUnprocessable()->assertJsonValidationErrors('receipt');
    }
    $this->assertDatabaseCount('finance_expense_receipt_objects', 0);
    $this->post($store, expenseEvidence($ack))->assertOk();
    $version = FinanceExpense::query()->sole()->currentEvidence;
    $input = ['evidence_version_id' => $version->id];
    $validate = route('fuel.finance-expense.validate', $fuel);
    $this->actingAs($validator)->postJson($validate, $input)->assertUnprocessable()->assertJsonValidationErrors('receipt');
    $this->postJson($validate, $input + $ack)->assertOk();
    $download = route('fuel.finance-expense.download', [$fuel, 1]);
    config(['finance_expenses.receipt_keys' => []]);
    $this->get($download)->assertNotFound();

    config(['finance_expenses.receipt_storage_driver' => 'local']);
    $this->actingAs($actor)->post($store, expenseEvidence($ack))->assertForbidden();
    Storage::disk('finance_receipts')->assertDirectoryEmpty('/');
    Http::assertNothingSent();
});

it('keeps strict inline mode closed and preserves historical quarantine and oversized receipts', function () {
    expenseDatabaseStorage();
    $actor = User::factory()->create(['role' => 'maintenance']);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expenseProviderPilot($actor, $validator);
    $oldFuel = expenseFuel();
    $old = UploadedFile::fake()->createWithContent('historical.pdf', expenseFixturePdf(5_242_881));
    $this->actingAs($actor)->post(route('fuel.finance-expense.store', $oldFuel), expenseEvidence(['receipt' => $old]))->assertOk();
    app()->forgetInstance(FinanceExpenseReceiptScanner::class);
    $pendingFuel = expenseFuel();
    $pending = expenseEvidence(['receipt_number' => '001-010']);
    $pendingRoute = route('fuel.finance-expense.store', $pendingFuel);
    $this->post($pendingRoute, $pending)->assertOk();
    config(['finance_expenses.inline_receipts_enabled' => true]);
    $this->post($pendingRoute, $pending)->assertForbidden();
    config(['finance_expenses.capstone_document_policy' => 'synthetic']);
    app()->instance('env', 'production');
    expect(app(FinanceExpenseReceipts::class)->capstoneEnabled())->toBeFalse();
    app()->instance('env', 'testing');
    $original = FinanceExpense::query()->where('source_fuel_log_id', $oldFuel->id)->sole()->currentEvidence;
    $this->get(route('fuel.finance-expense.download', [$oldFuel, 1]))->assertOk();
    $this->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $oldFuel), ['evidence_version_id' => $original->id])
        ->assertUnprocessable()->assertSee('5,242,880 bytes');
    $quarantine = FinanceExpense::query()->where('source_fuel_log_id', $pendingFuel->id)->sole()->currentEvidence;
    $this->actingAs($actor)->post($pendingRoute, array_replace($pending, [
        'expected_evidence_version_id' => $quarantine->id, 'capstone_policy_acknowledged' => true,
    ]))->assertUnprocessable()->assertJsonValidationErrors('receipt');
    expect($quarantine->fresh()->scan_state)->toBe('quarantined');
    $this->get(route('fuel.finance-expense.download', [$pendingFuel, 1]))->assertNotFound();
});

it('blocks inline evidence rejection from retries and preserves the claim during reconciliation', function (string $error) {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this, inline: true);
    Http::fake(fn (Request $request) => $request->method() === 'GET'
        ? Http::response(['error' => 'NOT_FOUND', 'message' => 'Fixture absent'], 404)
        : Http::response(['error' => $error, 'message' => 'Fixture evidence rejection'], 422));
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true, 'evidence_reviewed' => true])->assertForbidden();
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertOk();
    $operation = $expense->operations()->sole();
    expect($operation->attempts)->toBe(1)->and($operation->lookups)->toBe(1)
        ->and($operation->result_code)->toBe(strtolower($error))
        ->and($operation->state)->toBe('reconciliation_required')
        ->and(DB::table('finance_expense_receipt_claims')->count())->toBe(1);
    Http::assertSentCount(2);
})->with(['EVIDENCE_INVALID', 'EVIDENCE_CHECKSUM_MISMATCH']);

it('reconstructs the same inline request only after authoritative absence and bounds serialized JSON', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this, inline: true);
    $wire = [];
    Http::fake(function (Request $request) use (&$wire) {
        if ($request->method() === 'GET') {
            return Http::response(['error' => 'NOT_FOUND', 'message' => 'Fixture absent'], 404);
        }
        $wire[] = hash('sha256', $request->body());
        expect($request->data()['evidence'])->not->toHaveKey('url')->toHaveKey('content_base64');
        if (count($wire) === 1) {
            throw new ConnectionException('Synthetic timeout');
        }

        return Http::response(expenseProviderJson($request->data()) + ['duplicate' => false], 201);
    });
    $client = app(FinanceExpenseHttpClient::class);
    expect($client->write('submit', $expense->fleet_transaction_id, ['fixture' => str_repeat('/', 7_500_000)])['code'])->toBe('unavailable');
    Http::assertNothingSent();
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true])->assertOk();
    expect($wire)->toHaveCount(2)->and($wire[0])->toBe($wire[1])
        ->and($expense->operations()->sole()->attempts)->toBe(2)->and($expense->fresh()->accepted_revision)->toBe(1);
});

it('discards a provider response that reflects inline receipt contents into a status field', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this, inline: true);
    Http::fake(function (Request $request) {
        $requestData = $request->data();
        $result = expenseProviderJson($requestData, overrides: [
            'review_remarks' => substr($requestData['evidence']['content_base64'], 0, 80),
        ]);

        return Http::response($result + ['duplicate' => false], 201);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    expect($expense->fresh()->provider_observation)->toBeNull()
        ->and($expense->operations()->sole()->result_code)->toBe('ambiguous');
});

it('fails closed on invalid provider success and unexpected later-phase statuses', function ($override) {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    Http::fake(fn (Request $request) => Http::response(
        expenseProviderJson($request->data(), overrides: $override) + ['duplicate' => false], 201,
    ));
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    expect($expense->fresh()->accepted_revision)->toBe(0)
        ->and($expense->operations()->sole()->state)->toBe('reconciliation_required');
    if (($override['status'] ?? null) === 'PAID') {
        expect($expense->events()->where('type', 'provider_contract_change')->value('result_code'))->toBe('PAID');
    }
})->with([
    'wrong cost center' => [['cost_center_code' => 'OTHER']],
    'numeric amount' => [['total_amount' => 112]],
    'wrong amount' => [['total_amount' => '110.00']],
    'bad revision' => [['current_revision' => 2]],
    'invalid timestamp' => [['created_at' => '2026-02-31T00:00:00.000Z']],
    'credential echo' => [['review_remarks' => 'synthetic-expense-credential']],
    'accounting data' => [['journal_entry_number' => 'J-1']],
    'paid' => [['status' => 'PAID']],
]);

it('reconciles a returned correction, replaces the old claim only upon acceptance and cancels idempotently', function (bool $inline, string $preparerRole) {
    [$actor, $validator, $fuel, $expense, $confirmation] = expenseProviderFixture($this, inline: $inline, preparerRole: $preparerRole);
    $acknowledgement = $inline ? ['capstone_policy_acknowledged' => true] : [];
    $provider = null;
    $failCorrection = true;
    Http::fake(function (Request $request) use (&$provider, &$failCorrection, $expense, $inline) {
        $wire = $request->data();
        $duplicate = false;
        if ($request->method() === 'GET') {
            expect($request->url())->toEndWith('/expenses/'.$expense->fleet_transaction_id);

            return Http::response($provider);
        }
        if ($provider === null) {
            $provider = expenseProviderJson($wire);

            return Http::response($provider + ['duplicate' => false], 201);
        }
        $current = $provider['data'];
        $history = $current['status_history'];
        if ($request->method() === 'PUT') {
            expect($request->url())->toEndWith('/expenses/'.$expense->fleet_transaction_id)
                ->and($wire['revision'])->toBe(2)->and($wire['receipt_number'])->toBe('A000-205');
            if ($inline) {
                expect($wire['evidence'])->not->toHaveKey('url')
                    ->and(hash('sha256', base64_decode($wire['evidence']['content_base64'], true)))->toBe($wire['evidence']['sha256']);
            }
            $history[] = ['sequence' => 3, 'status' => 'SUBMITTED', 'revision' => 2, 'at' => '2026-12-06T01:03:02.123Z',
                'by' => 'FLEET_API', 'remarks' => null];
            $prior = $current['revisions'][0];
            $prior['status'] = 'SUPERSEDED';
            $provider = expenseProviderJson($wire, $history, [$prior]);
            if ($failCorrection) {
                $failCorrection = false;

                return Http::response('Fixture lost response', 502);
            }
        } else {
            expect($request->url())->toEndWith('/expenses/'.$expense->fleet_transaction_id.'/cancel')
                ->and($wire)->toBe(['revision' => 2, 'reason' => 'Invoice withdrawn']);
            $history[] = ['sequence' => 4, 'status' => 'CANCELLED', 'revision' => 2, 'at' => '2026-12-06T01:04:02.123Z',
                'by' => 'FLEET_API', 'remarks' => null];
            $provider['data'] = array_replace($current, ['status' => 'CANCELLED', 'status_history' => $history,
                'cancellation_reason' => $wire['reason'], 'updated_at' => end($history)['at']]);
            $duplicate = true;
        }

        return Http::response($provider + ['duplicate' => $duplicate]);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $provider['data']['status'] = 'RETURNED';
    $provider['data']['review_remarks'] = '<b>Correct receipt</b>';
    $provider['data']['updated_at'] = '2026-12-06T01:02:02.123Z';
    $provider['data']['status_history'][] = ['sequence' => 2, 'status' => 'RETURNED', 'revision' => 1,
        'at' => '2026-12-06T01:02:02.123Z', 'by' => 'FINANCE', 'remarks' => '<b>Correct receipt</b>'];
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertOk();
    $this->get(route('fuel.finance-expense.show', $fuel))->assertSee('Prepare corrected evidence')->assertDontSee('<b>Correct receipt</b>', false);
    $oldClaim = $expense->canonical_document_claim;
    $this->post(route('fuel.finance-expense.store', $fuel), expenseEvidence($acknowledgement + [
        'expected_evidence_version_id' => $expense->currentEvidence->id, 'receipt_number' => '000-205',
    ]))->assertOk();
    $claims = DB::table('finance_expense_receipt_claims')->where('finance_expense_id', $expense->id);
    expect($claims->count())->toBe(2)->and((clone $claims)->where('document_key', $oldClaim)->exists())->toBeTrue();
    $version = $expense->fresh()->currentEvidence;
    $confirmation['evidence_version_id'] = $version->id;
    $this->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $fuel), $confirmation + $acknowledgement)->assertOk();
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertUnprocessable();
    $confirmation['revision'] = 2;
    $this->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    expect($expense->fresh()->accepted_revision)->toBe(1)->and($claims->count())->toBe(2);
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertOk();
    expect($expense->fresh()->accepted_revision)->toBe(2)->and($claims->count())->toBe(1)
        ->and((clone $claims)->where('document_key', $oldClaim)->exists())->toBeFalse()
        ->and($expense->evidenceVersions()->count())->toBe(2);
    $cancel = ['revision' => 2, 'reason' => 'Invoice withdrawn', 'confirm' => true];
    $this->postJson(expenseProviderOperation($fuel, 'cancel'), $cancel)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'cancel'), $cancel)->assertOk();
    expect($claims->count())->toBe(0)
        ->and($expense->fresh()->provider_observation['status'])->toBe('CANCELLED')
        ->and($expense->operations()->where('kind', 'cancel')->sole()->attempts)->toBe(1)
        ->and($expense->providerEvents()->count())->toBe(4);
    Http::assertSentCount(6);
})->with([
    'maintenance signed receipt' => [false, 'maintenance'],
    'maintenance inline receipt' => [true, 'maintenance'],
    'dispatcher signed receipt' => [false, 'dispatcher'],
    'dispatcher inline receipt' => [true, 'dispatcher'],
]);

it('retains the claim when Finance rejects the expense and ignores older observations', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    $detail = null;
    Http::fake(function (Request $request) use (&$detail) {
        if ($request->method() === 'POST') {
            $detail = expenseProviderJson($request->data());

            return Http::response($detail + ['duplicate' => false], 201);
        }

        return Http::response($detail);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $old = $detail;
    $detail['data']['status'] = 'REJECTED';
    $detail['data']['rejection_reason'] = 'Fixture reject';
    $detail['data']['updated_at'] = '2026-12-06T02:01:02.123Z';
    $detail['data']['status_history'][] = [
        'sequence' => 2, 'status' => 'REJECTED', 'revision' => 1, 'at' => '2026-12-06T02:01:02.123Z', 'by' => 'FINANCE', 'remarks' => null,
    ];
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertOk();
    $detail = $old;
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertOk();
    expect($expense->fresh()->provider_observation['status'])->toBe('REJECTED')
        ->and($expense->providerEvents()->count())->toBe(2)
        ->and(DB::table('finance_expense_receipt_claims')->where('finance_expense_id', $expense->id)->count())->toBe(1);
});

it('maintains the inclusive cursor anchor across a partial-page failure and ignores unknown references', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    $detail = null;
    $listQueries = [];
    $failPage = true;
    $at = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
    Http::fake(function (Request $request) use (&$detail, &$listQueries, &$failPage, $at, $expense) {
        if ($request->method() === 'POST') {
            $detail = expenseProviderJson($request->data());

            return Http::response($detail + ['duplicate' => false], 201);
        }
        if (str_contains($request->url(), '?')) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $listQueries[] = $query;
            $known = ['fleet_transaction_id' => $expense->fleet_transaction_id, 'status' => 'SUBMITTED', 'updated_at' => $at];
            $items = ! isset($query['cursor']) ? [$known, ['fleet_transaction_id' => 'unknown-id', 'status' => 'SUBMITTED']]
                : [array_diff_key($known, ['updated_at' => true])];
            $next = ! isset($query['cursor']) ? 'cursor+/=' : null;

            return Http::response(['data' => $items, 'meta' => ['limit' => 50, 'next_cursor' => $next]]);
        }
        if ($failPage && count($listQueries) === 2) {
            $failPage = false;

            return Http::response([], 503);
        }

        return Http::response($detail);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'sync'))->assertOk()->assertSee('paused');
    $checkpoint = DB::table('finance_expense_sync_checkpoints')->sole();
    expect($checkpoint->cursor)->toBe('cursor+/=')->and($checkpoint->anchor)->toBe($listQueries[0]['updated_since']);
    $this->postJson(expenseProviderOperation($fuel, 'sync'))->assertOk()->assertSee('complete');
    $finished = DB::table('finance_expense_sync_checkpoints')->sole();
    expect($listQueries[1])->toBe($listQueries[2])->and($listQueries[2]['cursor'])->toBe('cursor+/=')
        ->and($finished->cursor)->toBeNull()->and($finished->anchor)->toBe($at)
        ->and($expense->providerEvents()->count())->toBe(1)->and(FinanceExpense::count())->toBe(1);
});

it('bounds lookup and resend on provider errors and never interprets a generic 404 as authoritative', function ($http, $code, $attempts) {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    Http::fake(function (Request $request) use ($http, $code) {
        if ($request->method() === 'GET') {
            return $code === 'HTML' ? Http::response('<html>Not found</html>', 404, ['Content-Type' => 'text/html'])
                : Http::response(['error' => 'NOT_FOUND', 'message' => 'Fixture absent'], 404);
        }

        return Http::response(['error' => $code, 'message' => 'Fixture'], $http);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    for ($count = 0; $count < 4; $count++) {
        $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true])->assertOk();
    }
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true])->assertUnprocessable();
    expect($expense->operations()->sole()->attempts)->toBe($attempts)
        ->and($expense->operations()->sole()->lookups)->toBe(4)->and($expense->fresh()->accepted_revision)->toBe(0);
})->with([
    'generic 404' => [502, 'HTML', 1],
    'evidence unavailable' => [422, 'EVIDENCE_UNAVAILABLE', 2],
    'idempotency conflict' => [409, 'IDEMPOTENCY_CONFLICT', 1],
]);

it('stops on a duplicate receipt and requires investigation before retrying a checksum conflict', function ($http, $code, $status) {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    Http::fake(fn () => Http::response(['error' => $code, 'message' => 'Fixture', 'existing_reference' => 'FX-OTHER'], $http));
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true])->assertStatus($status);
    expect($expense->operations()->sole()->state)->toBe($status === 403 ? 'failed' : 'reconciliation_required')
        ->and($expense->fresh()->accepted_revision)->toBe(0)
        ->and(DB::table('finance_expense_receipt_claims')->where('finance_expense_id', $expense->id)->count())->toBe(1);
    Http::assertSentCount(1);
})->with([[409, 'DUPLICATE_RECEIPT', 403], [422, 'EVIDENCE_CHECKSUM_MISMATCH', 422]]);

it('denies unsupported origins, reused keys, incomplete write readiness and mixed unsafe DNS answers', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    Http::fake();
    $client = app(FinanceExpenseHttpClient::class);
    expect($client->write('submit', $expense->fleet_transaction_id, ['fixture' => str_repeat('x', 16_385)])['code'])
        ->toBe('unavailable');
    config(['services.finance.outbound.key' => 'synthetic-expense-credential']);
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertForbidden();
    config(['services.finance.outbound.key' => 'different-budget-fixture', 'finance_expenses.readiness_verified' => false]);
    $this->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertForbidden();
    config(['finance_expenses.api_base_url' => 'https://unapproved.example', 'finance_expenses.readiness_verified' => true]);
    expect($client->detail($expense->fleet_transaction_id)['code'])->toBe('unavailable');
    config(['finance_expenses.api_base_url' => 'https://'.FinanceExpenseHttpClient::HOST]);
    app()->instance(FinanceHostResolver::class, new class extends FinanceHostResolver
    {
        public function addresses(string $host): array
        {
            return ['1.1.1.1', '169.254.10.10'];
        }
    });
    expect(app(FinanceExpenseHttpClient::class)->detail($expense->fleet_transaction_id)['code'])->toBe('unavailable');
    Http::assertNothingSent();
});

it('shares the expense quota across detail and cursor calls and rejects redirects without following them', function () {
    [, , , $expense] = expenseProviderFixture($this);
    Http::fake(fn () => Http::response('', 302, ['Location' => 'https://unapproved.example']));
    $client = app(FinanceExpenseHttpClient::class);
    expect($client->detail($expense->fleet_transaction_id)['code'])->toBe('ambiguous');
    $budget = new FinanceRequestBudget('expense');
    for ($attempt = 0; $attempt < 59; $attempt++) {
        $budget->reserve();
    }
    expect($client->page('2026-12-06T00:00:00.000Z', null)['code'])->toBe('rate_limited');
    expect(fn () => (new FinanceRequestBudget)->reserve())->not->toThrow(Throwable::class);
    Http::assertSentCount(1);
});

it('allows the retry-after delay to elapse before checking a request that Finance is processing', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    $wire = null;
    Http::fake(function (Request $request) use (&$wire) {
        if ($request->method() === 'POST') {
            $wire = $request->data();

            return Http::response(['error' => 'REQUEST_IN_PROGRESS', 'message' => 'Fixture'], 409,
                ['Content-Type' => 'application/json', 'Retry-After' => '5']);
        }

        return Http::response(expenseProviderJson($wire));
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertUnprocessable();
    $this->travel(6)->seconds();
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertOk();
    Http::assertSentCount(2);
    expect($expense->operations()->sole()->state)->toBe('accepted')->and($expense->fresh()->accepted_revision)->toBe(1);
});

it('preserves a Phase 10E snapshot and permits revalidation of the same immutable evidence under v1', function () {
    $fuel = expenseFuel();
    $preparer = User::factory()->create(['role' => 'maintenance']);
    $validator = User::factory()->create(['role' => 'fleet_manager']);
    expensePilot($preparer, $validator);
    expenseCleanScanner();
    $this->actingAs($preparer)->post(route('fuel.finance-expense.store', $fuel), expenseEvidence())->assertOk();
    $expense = FinanceExpense::sole();
    $version = $expense->currentEvidence;
    $legacy = $expense->requests()->create([
        'finance_expense_evidence_version_id' => $version->id, 'revision' => 1, 'contract_version' => 2,
        'snapshot' => ['fixture' => 'phase 10E'], 'payload_sha256' => hash('sha256', 'fixture'),
        'validated_by' => $validator->id, 'validated_at' => now(),
    ]);
    $this->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $fuel),
        ['evidence_version_id' => $version->id])->assertOk();
    expect($expense->requests()->count())->toBe(2)
        ->and($legacy->fresh()->snapshot)->toBe(['fixture' => 'phase 10E'])
        ->and($expense->requests()->where('contract_version', FinanceExpensePayload::CONTRACT_VERSION)->sole()->snapshot['vendor_name'])->toBe('Synthetic Fuel');
});

it('permits status reads while preparation and writes are paused, and keeps idempotency conflicts for manual review', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    $detail = null;
    Http::fake(function (Request $request) use (&$detail) {
        if ($request->method() === 'POST') {
            $detail = expenseProviderJson($request->data());

            return Http::response(['error' => 'IDEMPOTENCY_CONFLICT', 'message' => 'Fixture'], 409);
        }

        return Http::response($detail);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    config(['finance_expenses.preparation_enabled' => false, 'finance_expenses.write_enabled' => false]);
    $this->get(route('fuel.finance-expense.show', $fuel))->assertOk()->assertSee('Refresh Finance status')->assertDontSee('Confirm submission');
    $this->postJson(expenseProviderOperation($fuel, 'refresh'))->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true])->assertForbidden();
    expect($expense->fresh()->accepted_revision)->toBe(0)
        ->and($expense->operations()->sole()->result_code)->toBe('idempotency_conflict');
    Http::assertSentCount(2);
});

it('does not promote the checkpoint when Finance sends a repeated cursor', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    $timestamps = [];
    Http::fake(function (Request $request) use (&$timestamps) {
        if ($request->method() === 'POST') {
            return Http::response(expenseProviderJson($request->data()) + ['duplicate' => false], 201);
        }
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        $timestamps[] = $query['updated_since'];

        return Http::response(['data' => [], 'meta' => ['limit' => 50, 'next_cursor' => 'repeated-cursor']]);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'sync'))->assertOk()->assertSee('paused');
    $checkpoint = DB::table('finance_expense_sync_checkpoints')->sole();
    expect($timestamps)->toBe([$checkpoint->anchor, $checkpoint->anchor])
        ->and($checkpoint->cursor)->toBe('repeated-cursor')
        ->and($expense->providerEvents()->count())->toBe(1);
    Http::assertSentCount(3);
});

it('falls back to detail on two abbreviated entries at the same inclusive timestamp', function () {
    [$actor, $validator, $first, $expense, $confirmation] = expenseProviderFixture($this);
    $second = expenseFuel();
    $this->actingAs($actor)->post(route('fuel.finance-expense.store', $second),
        expenseEvidence(['receipt_number' => '000-666']))->assertOk();
    $secondExpense = FinanceExpense::query()->where('source_fuel_log_id', $second->id)->sole();
    $this->actingAs($validator)->postJson(route('fuel.finance-expense.validate', $second),
        ['evidence_version_id' => $secondExpense->currentEvidence->id])->assertOk();
    $details = [];
    $at = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
    $ids = [$expense->fleet_transaction_id, $secondExpense->fleet_transaction_id];
    $list = [];
    Http::fake(function (Request $request) use (&$details, &$list, $ids, $at) {
        if ($request->method() === 'POST') {
            $wire = $request->data();
            $details[$wire['fleet_transaction_id']] = expenseProviderJson($wire, overrides: [
                'finance_reference' => 'FX-'.(array_search($wire['fleet_transaction_id'], $ids, true) + 1),
            ]);

            return Http::response($details[$wire['fleet_transaction_id']] + ['duplicate' => false], 201);
        }
        if (str_contains($request->url(), '?')) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $list[] = $query;
            $items = array_map(static fn (string $id): array => [
                'fleet_transaction_id' => $id, 'status' => 'SUBMITTED', 'updated_at' => $at,
            ], $ids);

            return Http::response(['data' => $items, 'meta' => ['limit' => 50, 'next_cursor' => null]]);
        }

        return Http::response($details[basename($request->url())]);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($first, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($second, 'submit'),
        array_replace($confirmation, ['evidence_version_id' => $secondExpense->currentEvidence->id]))->assertOk();
    $this->postJson(expenseProviderOperation($first, 'sync'))->assertOk()->assertSee('complete');
    $this->postJson(expenseProviderOperation($first, 'sync'))->assertOk()->assertSee('complete');
    expect($list[1]['updated_since'])->toBe($at)->and($expense->providerEvents()->count())->toBe(1)
        ->and($secondExpense->providerEvents()->count())->toBe(1);
    Http::assertSentCount(8);
});

it('fails closed when the configured private scanner socket is unavailable', function () {
    config([
        'finance_expenses.clamav_socket' => '/run/finance-phase10f-test-missing/clamd.sock',
        'finance_expenses.scan_timeout' => 1,
    ]);
    $scanner = app(ClamAvFinanceExpenseScanner::class);
    expect($scanner->ready())->toBeFalse()->and($scanner->isClean('synthetic', 'application/pdf'))->toBeFalse();
});

it('resends a checksum error only after explicit investigation and authoritative absence', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    $writes = 0;
    Http::fake(function (Request $request) use (&$writes) {
        if ($request->method() === 'GET') {
            return Http::response(['error' => 'NOT_FOUND', 'message' => 'Fixture absent'], 404);
        }
        if (++$writes === 1) {
            return Http::response(['error' => 'EVIDENCE_CHECKSUM_MISMATCH', 'message' => 'Fixture mismatch'], 422);
        }

        return Http::response(expenseProviderJson($request->data()) + ['duplicate' => false], 201);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true])->assertUnprocessable();
    Http::assertSentCount(1);
    $this->postJson(expenseProviderOperation($fuel, 'retry'), ['confirm' => true, 'evidence_reviewed' => true])->assertOk();
    Http::assertSentCount(3);
    expect($writes)->toBe(2)->and($expense->fresh()->accepted_revision)->toBe(1);
});

it('records a later-phase list observation for review without changing state or the checkpoint', function () {
    [$actor, , $fuel, $expense, $confirmation] = expenseProviderFixture($this);
    Http::fake(function (Request $request) use ($expense) {
        if ($request->method() === 'POST') {
            return Http::response(expenseProviderJson($request->data()) + ['duplicate' => false], 201);
        }

        return Http::response(['data' => [[
            'fleet_transaction_id' => $expense->fleet_transaction_id, 'status' => 'PAID',
        ]], 'meta' => ['limit' => 50, 'next_cursor' => 'later-phase-cursor']]);
    });
    $this->actingAs($actor)->postJson(expenseProviderOperation($fuel, 'submit'), $confirmation)->assertOk();
    $this->postJson(expenseProviderOperation($fuel, 'sync'))->assertOk()->assertSee('paused');
    expect($expense->fresh()->provider_observation['status'])->toBe('SUBMITTED')
        ->and($expense->events()->where('type', 'provider_contract_change')->value('result_code'))->toBe('PAID')
        ->and(DB::table('finance_expense_sync_checkpoints')->sole()->cursor)->toBeNull();
    Http::assertSentCount(2);
});
