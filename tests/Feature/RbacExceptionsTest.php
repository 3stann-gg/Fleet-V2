<?php

use App\Models\AuditLog;
use App\Models\FleetSetting;
use App\Models\TrafficViolation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function rbacExceptionState(): array
{
    return collect(['fleet_settings', 'traffic_violations', 'audit_logs', 'users'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

function rbacExceptionReview(array $overrides = []): array
{
    return array_replace([
        'responsibility' => 'hospital_fleet',
        'responsibility_notes' => 'Verified the synthetic citation details.',
        'status' => 'under_review',
    ], $overrides);
}

it('allows only IT Admin to patch General Fleet settings and audits only changed keys', function () {
    $admin = User::factory()->create(['role' => 'it_admin']);
    $stored = [
        'version' => 1,
        'general' => ['organizationName' => 'Synthetic Hospital', 'legacyField' => ['keep' => true], 'contactEmail' => 'old@example.test'],
        'vehicles' => ['defaultStatus' => 'Available'],
        'notifications' => ['browserNotifications' => false],
        'security' => ['privateSetting' => 'synthetic-protected-value'],
    ];
    $record = FleetSetting::create(['settings' => $stored]);
    $patch = [
        'organizationName' => 'Renamed Synthetic Hospital', 'fleetUnitName' => 'Transport',
        'contactEmail' => null, 'contactPhone' => '555-0100', 'defaultLandingPage' => 'dashboard', 'defaultRowsPerPage' => '25',
    ];
    $this->actingAs($admin)->putJson(route('settings.update'), ['settings' => ['general' => $patch]])
        ->assertSuccessful()->assertJsonPath('settings.general.defaultRowsPerPage', 25);
    $patch['defaultRowsPerPage'] = 25;
    $expected = $stored;
    $expected['general'] = array_replace($stored['general'], $patch);
    expect($record->fresh()->settings)->toBe($expected)
        ->and($record->fresh()->updated_by)->toBe($admin->id);
    $audit = AuditLog::query()->where('module', 'Settings')->sole();
    expect($audit->user_id)->toBe($admin->id)
        ->and($audit->old_values)->toBe(['settings' => ['general' => ['organizationName' => 'Synthetic Hospital', 'contactEmail' => 'old@example.test']]])
        ->and($audit->new_values)->toBe(['settings' => ['general' => $patch]]);
    $before = rbacExceptionState();
    $this->putJson(route('settings.update'), ['settings' => ['general' => ['organizationName' => $patch['organizationName']]]])->assertSuccessful();
    expect(rbacExceptionState())->toBe($before);
});

it('initializes only submitted General settings when no settings row exists', function () {
    $admin = User::factory()->create(['role' => 'it_admin']);
    $this->actingAs($admin)->putJson(route('settings.update'), ['settings' => ['general' => ['fleetUnitName' => 'Synthetic Transport']]])
        ->assertSuccessful();
    expect(FleetSetting::query()->sole()->settings)->toBe(['general' => ['fleetUnitName' => 'Synthetic Transport']]);
});

it('rejects mixed or protected Settings fields atomically', function (array $payload) {
    $admin = User::factory()->create(['role' => 'it_admin']);
    FleetSetting::create(['settings' => ['general' => ['organizationName' => 'Original'], 'vehicles' => ['defaultStatus' => 'Available']]]);
    $before = rbacExceptionState();
    $this->actingAs($admin)->putJson(route('settings.update'), $payload, ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
    expect(rbacExceptionState())->toBe($before);
})->with([
    'module settings mixed with allowed field' => [['settings' => ['general' => ['organizationName' => 'Changed'], 'vehicles' => ['defaultStatus' => 'Maintenance']]]],
    'unknown nested key even when null' => [['settings' => ['general' => ['organizationName' => 'Changed', 'apiKey' => null]]]],
    'dotted literal key' => [['settings' => ['general.organizationName' => 'Changed']]],
    'top-level privilege field' => [['settings' => ['general' => ['organizationName' => 'Changed']], 'role' => 'it_admin']],
    'protected regional preferences' => [['settings' => ['regional' => ['currencyCode' => 'USD']]]],
]);

it('validates allowed settings values without changing persisted state', function (string $field, mixed $value) {
    $admin = User::factory()->create(['role' => 'it_admin']);
    $before = rbacExceptionState();
    $this->actingAs($admin)->putJson(route('settings.update'), ['settings' => ['general' => [$field => $value]]])
        ->assertUnprocessable()->assertJsonValidationErrors('settings.general.'.$field);
    expect(rbacExceptionState())->toBe($before);
})->with([
    ['organizationName', ''], ['fleetUnitName', ['slug' => 'forged']], ['contactEmail', 'invalid'],
    ['contactPhone', 12345], ['defaultLandingPage', '/settings/accounts'], ['defaultRowsPerPage', 1000],
]);

it('denies broad settings writes and reset to the two administrator roles', function (string $role) {
    $user = User::factory()->create(['role' => $role]);
    FleetSetting::create(['settings' => ['general' => ['organizationName' => 'Original']]]);
    $before = rbacExceptionState();
    expect($user->can('settings.update'))->toBeFalse()->and($user->can('settings.general.update'))->toBe($role === 'it_admin');
    $this->actingAs($user)->postJson(route('settings.reset'))->assertForbidden();
    expect(rbacExceptionState())->toBe($before);
    if ($role === 'fleet_manager') {
        $this->putJson(route('settings.update'), ['settings' => ['general' => ['organizationName' => 'Changed']]])->assertForbidden();
        expect(rbacExceptionState())->toBe($before);
    }
})->with(['it_admin', 'fleet_manager']);

it('records a review and leaves Finance fields intact', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $violation = TrafficViolation::factory()->create([
        'fine_amount' => 1200, 'due_date' => now()->addWeek(), 'payment_status' => 'partially_paid',
        'payment_date' => today(), 'payment_reference' => 'SYNTHETIC-RECEIPT', 'settlement_notes' => 'Synthetic finance note',
    ]);
    $original = $violation->fresh()->getRawOriginal();
    $review = rbacExceptionReview();
    $this->actingAs($manager)->putJson(route('traffic-violations.review', $violation), $review)
        ->assertSuccessful();
    $after = $violation->fresh();
    expect($after->only(array_keys($review)))->toBe($review)->and($after->reviewed_by)->toBe($manager->id)
        ->and($after->reviewed_at)->not->toBeNull();
    $financialFields = array_flip(['fine_amount', 'due_date', 'payment_status', 'payment_date', 'payment_reference', 'settlement_notes']);
    expect(array_intersect_key($after->getRawOriginal(), $financialFields))->toBe(array_intersect_key($original, $financialFields));
    $audit = AuditLog::query()->where('action', 'Violation Reviewed')->where('auditable_id', $violation->id)->sole();
    expect($audit->user_id)->toBe($manager->id)->and($audit->new_values['responsibility_notes'])->toBe($review['responsibility_notes']);
});

it('rejects mixed review payloads with any protected fields and leaves all records intact', function (string $key, mixed $value) {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $violation = TrafficViolation::factory()->create();
    $before = rbacExceptionState();
    $this->actingAs($manager)->putJson(route('traffic-violations.review', $violation), rbacExceptionReview([$key => $value]), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertForbidden();
    expect(rbacExceptionState())->toBe($before);
})->with([
    ['fine_amount', 0], ['due_date', null], ['payment_status', 'paid'], ['payment_date', '2026-11-01'],
    ['payment_reference', 'FAKE'], ['settlement_notes', null], ['archived_at', '2026-11-01'],
    ['reviewed_by', 999], ['role', 'it_admin'],
]);

it('rejects citation writes outside each role authorization boundary', function (string $role, string $method, string $action) {
    $user = User::factory()->create(['role' => $role, 'remember_token' => null]);
    $violation = TrafficViolation::factory()->create(['status' => 'closed', 'archived_at' => $action === 'restore' ? now() : null]);
    $before = rbacExceptionState();
    $url = $action === 'store' ? route('traffic-violations.store') : route('traffic-violations.'.$action, $violation);
    $this->actingAs($user)->json($method, $url, ['reason' => 'Synthetic reason', 'status' => 'closed', 'payment_status' => 'paid'])
        ->assertForbidden();
    expect(rbacExceptionState())->toBe($before);
})->with([
    ['it_admin', 'PUT', 'review'], ['it_admin', 'POST', 'archive'], ['it_admin', 'POST', 'restore'],
    ['fleet_manager', 'POST', 'store'], ['fleet_manager', 'PUT', 'update'],
    ['dispatcher', 'PUT', 'review'], ['dispatcher', 'POST', 'archive'], ['dispatcher', 'PUT', 'settlement'],
    ['finance', 'PUT', 'review'], ['finance', 'POST', 'archive'], ['finance', 'POST', 'restore'],
]);

it('reviews historical payment records without allowing retired Finance accounts to settle', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $finance = User::factory()->create(['role' => 'finance', 'remember_token' => null]);
    $violation = TrafficViolation::factory()->create(['status' => 'for_settlement', 'payment_status' => 'unpaid', 'fine_amount' => 500]);
    $before = rbacExceptionState();
    $this->actingAs($manager)->putJson(route('traffic-violations.review', $violation), rbacExceptionReview(['status' => 'settled']))
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    expect(rbacExceptionState())->toBe($before);
    $details = $this->getJson(route('traffic-violations.show', $violation))->assertSuccessful();
    expect($details->json('review_statuses'))->not->toContain('settled');
    $this->actingAs($finance)->putJson(route('traffic-violations.settlement', $violation), ['payment_status' => 'salary_deducted'])
        ->assertForbidden();
    expect(rbacExceptionState())->toBe($before);
    $violation->update([
        'fine_amount' => 500, 'payment_status' => 'paid', 'payment_date' => today()->toDateString(),
        'payment_reference' => 'SYNTHETIC-RECEIPT',
    ]);
    expect($violation->fresh()->status)->toBe('for_settlement');
    $this->actingAs($manager)->putJson(route('traffic-violations.review', $violation), rbacExceptionReview(['status' => 'settled']))->assertSuccessful();
    expect($violation->fresh()->status)->toBe('settled')->and($violation->fresh()->payment_status)->toBe('paid');
});

it('archives and restores a resolved citation with its history and audited reasons', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $violation = TrafficViolation::factory()->create(['status' => 'closed', 'payment_status' => 'waived', 'fine_amount' => 500, 'resolved_at' => now()]);
    $original = $violation->fresh()->getRawOriginal();
    $this->actingAs($manager)->postJson(route('traffic-violations.archive', $violation), ['reason' => 'Resolved and reviewed.'])->assertSuccessful();
    $archived = $violation->fresh();
    expect($archived->archived_at)->not->toBeNull()->and($archived->archived_by)->toBe($manager->id);
    $this->postJson(route('traffic-violations.restore', $violation), ['reason' => 'Required for historical reconciliation.'])->assertSuccessful();
    expect(collect($violation->fresh()->getRawOriginal())->except('updated_at')->all())->toBe(collect($original)->except('updated_at')->all());
    foreach (['Violation Archived' => 'Resolved and reviewed.', 'Violation Restored' => 'Required for historical reconciliation.'] as $action => $reason) {
        $audit = AuditLog::query()->where('action', $action)->where('auditable_id', $violation->id)->sole();
        expect($audit->user_id)->toBe($manager->id)->and($audit->new_values['reason'])->toBe($reason);
    }
});

it('rejects ineligible archive and restore requests without writing an audit', function (array $attributes, string $action) {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $violation = TrafficViolation::factory()->create($attributes);
    $before = rbacExceptionState();
    $this->actingAs($manager)->postJson(route('traffic-violations.'.$action, $violation), ['reason' => 'Synthetic reason'])->assertUnprocessable();
    expect(rbacExceptionState())->toBe($before);
})->with([
    'unresolved' => [['status' => 'contested'], 'archive'],
    'unpaid' => [['status' => 'closed', 'payment_status' => 'unpaid'], 'archive'],
    'partly paid' => [['status' => 'dismissed', 'payment_status' => 'partially_paid'], 'archive'],
    'positive fine without disposition' => [['status' => 'closed', 'payment_status' => 'not_applicable', 'fine_amount' => 100], 'archive'],
    'unknown legacy status' => [['status' => 'closed', 'payment_status' => 'unknown'], 'archive'],
    'active record' => [['status' => 'closed'], 'restore'],
]);

it('requires reasons for review archive and restore before changing records', function (string $action, string $method, string $field) {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $violation = TrafficViolation::factory()->create([
        'status' => 'closed', 'archived_at' => $action === 'restore' ? now() : null,
    ]);
    $before = rbacExceptionState();
    $payload = $action === 'review' ? rbacExceptionReview(['responsibility_notes' => ' ']) : ['reason' => ' '];
    $this->actingAs($manager)->json($method, route('traffic-violations.'.$action, $violation), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(rbacExceptionState())->toBe($before);
})->with([
    ['review', 'PUT', 'responsibility_notes'], ['archive', 'POST', 'reason'], ['restore', 'POST', 'reason'],
]);

it('renders the authorized settings and citation controls', function (string $role) {
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);
    $active = TrafficViolation::factory()->create(['citation_number' => 'V23-OPEN']);
    $closed = TrafficViolation::factory()->create(['citation_number' => 'V23-CLOSED', 'status' => 'closed']);
    $archived = TrafficViolation::factory()->create(['citation_number' => 'V23-ARCHIVED', 'status' => 'closed', 'archived_at' => now()]);
    $this->actingAs($user);
    $page = $this->get(route('traffic-violations.index'))->assertSuccessful();
    $manager = $role === 'fleet_manager';
    foreach ([
        'data-action="review" data-id="'.$active->id.'"' => $manager,
        'data-action="archive" data-id="'.$active->id.'"' => false,
        'data-action="archive" data-id="'.$closed->id.'"' => $manager,
        'data-action="settlement" data-id="'.$active->id.'"' => $manager,
        'id="addTrafficViolationBtn"' => $role === 'dispatcher',
        'id="reviewPaymentStatus"' => false,
    ] as $marker => $visible) {
        $visible ? $page->assertSee($marker, false) : $page->assertDontSee($marker, false);
    }

    $archivePage = $this->get(route('traffic-violations.index', ['show_archived' => 1]))->assertSuccessful();
    $restoreMarker = 'data-action="restore" data-id="'.$archived->id.'"';
    $manager ? $archivePage->assertSee($restoreMarker, false) : $archivePage->assertDontSee($restoreMarker, false);

    $directory = getenv('FLEET_UI_EVIDENCE_DIR');
    if (is_string($directory) && is_dir($directory)) {
        file_put_contents($directory.'/v23-'.$role.'-citations.html', $page->getContent());
        file_put_contents($directory.'/v23-'.$role.'-archived.html', $archivePage->getContent());
        file_put_contents($directory.'/v23-'.$role.'-citation-fixtures.json', json_encode([
            'active' => $this->getJson(route('traffic-violations.show', $active))->assertSuccessful()->json(),
            'closed' => $this->getJson(route('traffic-violations.show', $closed))->assertSuccessful()->json(),
            'archived' => $this->getJson(route('traffic-violations.show', $archived))->assertSuccessful()->json(),
        ], JSON_THROW_ON_ERROR));
        if (in_array($role, ['fleet_manager', 'it_admin'], true)) {
            file_put_contents($directory.'/v23-'.$role.'-settings.html', $this->get(route('settings'))->assertSuccessful()->getContent());
        }
    }
})->with(['fleet_manager', 'it_admin', 'dispatcher']);

it('requires payment evidence before recording settlement', function (string $status) {
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $violation = TrafficViolation::factory()->create([
        'status' => 'for_settlement',
        'payment_status' => 'unpaid',
    ]);

    $before = rbacExceptionState();

    $this->actingAs($manager)
        ->putJson(route('traffic-violations.settlement', $violation), [
            'payment_status' => $status,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'payment_date',
            'payment_reference',
        ]);

    expect(rbacExceptionState())->toBe($before);
})->with(['paid', 'partially_paid']);
