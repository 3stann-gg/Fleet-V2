<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/*
| Phase 1A: report export security. All records are synthetic.
*/

function reportExportClient(TestCase $test): TestCase
{
    return $test
        ->withSession(['_token' => 'report-export-test-token'])
        ->withHeader('X-CSRF-TOKEN', 'report-export-test-token');
}

/** @return array<string, mixed> */
function reportExportPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'context' => 'reports',
        'format' => 'pdf',
        'report_type' => 'overview',
        'protected_file' => false,
        'current_password' => 'password',
        'filters' => ['date_range' => 'last30'],
    ], $overrides);
}

function reportExportVehicle(array $attributes = []): int
{
    $now = now();

    return DB::table('vehicles')->insertGetId(array_replace([
        'plate_number' => 'SYN-'.fake()->unique()->numerify('####'),
        'vehicle_type' => 'Ambulance', 'brand' => 'Synthetic', 'model' => 'Unit',
        'capacity' => 4, 'fuel_type' => 'Diesel', 'status' => 'Available',
        'created_at' => $now, 'updated_at' => $now,
    ], $attributes));
}

it('keeps normal report viewing working for every role with reports view access', function (string $role) {
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);
    reportExportVehicle(['plate_number' => 'VIEW-001']);

    $this->actingAs($user)->get(route('reports'))
        ->assertOk()
        ->assertSee('reportDateRange', false)
        ->assertSee('exportReportsPDF', false);

    $this->actingAs($user)->getJson(route('reports.data'))
        ->assertOk()
        ->assertJsonStructure(['vehicles', 'drivers', 'reservations', 'dispatches', 'maintenance', 'fuel', 'scope' => ['allowedReportTypes', 'viewOnly']])
        ->assertJsonPath('vehicles.0.plate_number', 'VIEW-001')
        ->assertJsonPath('scope.viewOnly', ! $user->hasPermission('reports.export'));
})->with(['fleet_manager', 'it_admin', 'dispatcher', 'maintenance']);

it('keeps reports closed to roles without reports view access', function (string $role) {
    $user = User::factory()->create(['role' => $role, 'status' => 'active']);

    $this->actingAs($user)->getJson(route('reports.data'))->assertForbidden();
})->with(['driver', 'department_head']);

it('preserves the approved reports view and export permission matrix', function () {
    $matrix = collect(['it_admin', 'fleet_manager', 'dispatcher', 'maintenance', 'department_head', 'driver'])
        ->mapWithKeys(fn (string $role): array => [$role => [
            'view' => in_array('reports.view', config("fleet_rbac.permissions.{$role}"), true),
            'export' => in_array('reports.export', config("fleet_rbac.permissions.{$role}"), true),
            'module' => config("fleet_rbac.modules.reports.{$role}"),
        ]])
        ->all();

    expect($matrix)->toBe([
        'it_admin' => ['view' => true, 'export' => false, 'module' => 'view'],
        'fleet_manager' => ['view' => true, 'export' => false, 'module' => 'view'],
        'dispatcher' => ['view' => true, 'export' => true, 'module' => 'limited'],
        'maintenance' => ['view' => true, 'export' => true, 'module' => 'limited'],
        'department_head' => ['view' => false, 'export' => false, 'module' => 'none'],
        'driver' => ['view' => false, 'export' => false, 'module' => 'none'],
    ]);
});

it('rejects unauthenticated, inactive and view-only users on the CSV export endpoint', function () {
    reportExportClient($this)->postJson(route('reports.export.csv'), reportExportPayload(['format' => 'csv']))
        ->assertUnauthorized();

    $inactive = User::factory()->create(['role' => 'dispatcher', 'status' => 'inactive']);
    reportExportClient($this)->actingAs($inactive)
        ->postJson(route('reports.export.csv'), reportExportPayload(['format' => 'csv']))
        ->assertForbidden();

    foreach (['fleet_manager', 'it_admin'] as $role) {
        $viewOnly = User::factory()->create(['role' => $role, 'status' => 'active']);
        reportExportClient($this)->actingAs($viewOnly)
            ->postJson(route('reports.export.csv'), reportExportPayload(['format' => 'csv']))
            ->assertForbidden();
    }

    expect(AuditLog::query()->count())->toBe(0);
});

it('requires export permission and confirmation for official print authorization', function () {
    $viewOnly = User::factory()->create(['role' => 'fleet_manager', 'status' => 'active']);
    reportExportClient($this)->actingAs($viewOnly)
        ->postJson(route('reports.export.authorize'), reportExportPayload(['format' => 'print']))
        ->assertForbidden();

    $dispatcher = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    reportExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), reportExportPayload(['format' => 'print', 'current_password' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    $response = reportExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), reportExportPayload(['format' => 'print']))
        ->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $audit = AuditLog::query()->sole();
    expect($audit->action)->toBe('Export Authorized')
        ->and($audit->new_values)->toMatchArray([
            'format' => 'print', 'context' => 'reports', 'report_type' => 'overview',
            'stage' => 'authorized', 'generated_by' => 'browser', 'confirmation' => 'verified',
        ])
        ->and($audit->description)->toContain('does not confirm');
});

it('does not let another user reuse an export confirmation in the same session', function () {
    $first = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $second = User::factory()->create(['role' => 'dispatcher', 'status' => 'active', 'password' => Hash::make('second-password')]);

    reportExportClient($this)->actingAs($first)
        ->postJson(route('reports.export.authorize'), reportExportPayload())
        ->assertOk();

    reportExportClient($this)->actingAs($second)
        ->postJson(route('reports.export.authorize'), reportExportPayload(['current_password' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    reportExportClient($this)->actingAs($second)
        ->postJson(route('reports.export.csv'), reportExportPayload(['format' => 'csv', 'current_password' => null]))
        ->assertUnprocessable();
});

it('ignores a confirmation timestamp that has no confirmed user', function () {
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);

    $this->withSession([
        '_token' => 'report-export-test-token',
        'secure_report_export_confirmed_at' => now()->timestamp,
    ])->withHeader('X-CSRF-TOKEN', 'report-export-test-token')
        ->actingAs($user)
        ->postJson(route('reports.export.authorize'), reportExportPayload(['current_password' => null]))
        ->assertUnprocessable();
});

it('expires a confirmation after 300 seconds and records how each export was confirmed', function () {
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $this->freezeTime();

    reportExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), reportExportPayload())
        ->assertOk()
        ->assertJsonPath('expires_in', 300);

    $this->travel(299)->seconds();
    reportExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), reportExportPayload(['current_password' => null]))
        ->assertOk();

    // Exactly 300 seconds old: expired. (Travelling the clock instead would trip the separate idle-session logout.)
    $this->withSession([
        'secure_report_export_confirmed_at' => now()->timestamp - 300,
        'secure_report_export_confirmed_user' => $user->id,
    ])->actingAs($user)
        ->postJson(route('reports.export.authorize'), reportExportPayload(['current_password' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    expect(AuditLog::query()->orderBy('id')->get()->pluck('new_values.confirmation')->all())
        ->toBe(['verified', 'reused']);
});

it('keeps password-attempt rate limiting on the CSV endpoint', function () {
    $user = User::factory()->create(['role' => 'maintenance', 'status' => 'active']);

    foreach (range(1, 5) as $attempt) {
        reportExportClient($this)->actingAs($user)
            ->postJson(route('reports.export.csv'), reportExportPayload([
                'format' => 'csv', 'current_password' => "wrong-{$attempt}",
            ]))
            ->assertUnprocessable();
    }

    reportExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.csv'), reportExportPayload(['format' => 'csv']))
        ->assertTooManyRequests();

    expect(AuditLog::query()->count())->toBe(0);
});

it('rejects unsupported formats, report types, date ranges and filter keys', function (array $overrides, string $field) {
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);

    reportExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), reportExportPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(AuditLog::query()->count())->toBe(0);
})->with([
    'unknown format' => [['format' => 'docx'], 'format'],
    'excel on reports (its button is server CSV)' => [['format' => 'excel'], 'format'],
    'unknown report type' => [['report_type' => 'payroll'], 'report_type'],
    'unknown date range' => [['filters' => ['date_range' => 'everything']], 'filters.date_range'],
    'quarter range not offered by reports' => [['filters' => ['date_range' => 'thisQuarter']], 'filters.date_range'],
    'unexpected filter key' => [['filters' => ['user_id' => 1]], 'filters'],
    'custom range without dates' => [['filters' => ['date_range' => 'custom']], 'filters.start_date'],
]);

it('keeps Excel authorization for the other module exports', function () {
    $dispatcher = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $maintenance = User::factory()->create(['role' => 'maintenance', 'status' => 'active']);

    reportExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), reportExportPayload([
            'context' => 'vehicles', 'format' => 'excel', 'report_type' => null,
        ]))
        ->assertOk();

    reportExportClient($this)->actingAs($maintenance)
        ->postJson(route('reports.export.authorize'), reportExportPayload([
            'context' => 'cost_analysis', 'format' => 'excel', 'report_type' => null,
            'filters' => ['date_range' => 'thisQuarter'],
        ]))
        ->assertOk();

    reportExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), reportExportPayload([
            'context' => 'cost_analysis', 'format' => 'excel', 'report_type' => null,
        ]))
        ->assertForbidden();
});

it('cannot widen the role data scope through report type or filters', function () {
    $vehicleId = reportExportVehicle(['plate_number' => 'SCOPE-001']);
    DB::table('maintenances')->insert([
        'vehicle_id' => $vehicleId, 'maintenance_number' => 'MNT-SYN-0001', 'maintenance_type' => 'Preventive',
        'description' => 'Synthetic service', 'maintenance_date' => now()->toDateString(),
        'cost' => 1234.50, 'status' => 'Completed',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $dispatcher = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);
    $maintenance = User::factory()->create(['role' => 'maintenance', 'status' => 'active']);

    reportExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.csv'), reportExportPayload(['format' => 'csv', 'report_type' => 'maintenance']))
        ->assertForbidden();

    reportExportClient($this)->actingAs($maintenance)
        ->postJson(route('reports.export.csv'), reportExportPayload(['format' => 'csv', 'report_type' => 'trips']))
        ->assertForbidden();

    $dispatcherOverview = reportExportClient($this)->actingAs($dispatcher)
        ->post(route('reports.export.csv'), reportExportPayload([
            'format' => 'csv', 'filters' => ['date_range' => 'last30', 'department' => 'all'],
        ]))
        ->assertOk()
        ->streamedContent();

    $maintenanceOverview = reportExportClient($this)->actingAs($maintenance)
        ->post(route('reports.export.csv'), reportExportPayload(['format' => 'csv']))
        ->assertOk()
        ->streamedContent();

    expect($dispatcherOverview)->toContain('"Maintenance Cost",0')
        ->and($maintenanceOverview)->toContain('"Maintenance Cost",1234.5');
});

it('records a server-generated CSV accurately without passwords or report contents', function () {
    reportExportVehicle(['plate_number' => 'AUDIT-001', 'department' => 'Emergency']);
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);

    $response = reportExportClient($this)->actingAs($user)
        ->post(route('reports.export.csv'), reportExportPayload([
            'format' => 'csv', 'report_type' => 'utilization',
            'filters' => ['date_range' => 'last7', 'department' => 'Emergency'],
        ]))
        ->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Type'))->toContain('text/csv')
        ->and($response->streamedContent())->toContain('AUDIT-001');

    $audit = AuditLog::query()->sole();
    $encoded = json_encode($audit->toArray());

    expect($audit->action)->toBe('Exported')
        ->and($audit->user_id)->toBe($user->id)
        ->and($audit->new_values)->toMatchArray([
            'format' => 'csv', 'context' => 'reports', 'report_type' => 'utilization',
            'record_count' => 1, 'stage' => 'server_file_generated', 'generated_by' => 'server',
            'confirmation' => 'verified',
        ])
        ->and($audit->new_values['filters'])->toBe(['date_range' => 'last7', 'department' => 'Emergency'])
        ->and($audit->description)->toContain('not confirmed')
        ->and($encoded)->not->toContain('AUDIT-001')
        ->and($encoded)->not->toContain('"password"');
});

it('neutralizes spreadsheet formulas, including tab and carriage-return prefixes', function () {
    reportExportVehicle(['plate_number' => '=HYPERLINK("x")', 'department' => "\tTabbed"]);
    reportExportVehicle(['plate_number' => '+SUM(1)', 'department' => '@cmd']);
    reportExportVehicle(['plate_number' => "\rReturn", 'department' => '-Dept']);
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);

    $content = reportExportClient($this)->actingAs($user)
        ->post(route('reports.export.csv'), reportExportPayload(['format' => 'csv', 'report_type' => 'utilization']))
        ->assertOk()
        ->streamedContent();

    expect($content)->toContain("'=HYPERLINK")
        ->and($content)->toContain("'+SUM(1)")
        ->and($content)->toContain("'@cmd")
        ->and($content)->toContain("'\tTabbed")
        ->and($content)->toContain("'\rReturn")
        ->and($content)->toContain("'-Dept");
});

it('produces a header-only CSV for an empty report', function () {
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);

    $content = reportExportClient($this)->actingAs($user)
        ->post(route('reports.export.csv'), reportExportPayload(['format' => 'csv', 'report_type' => 'trips']))
        ->assertOk()
        ->streamedContent();

    expect(trim(str_replace("\xEF\xBB\xBF", '', $content)))
        ->toBe('"Trip No.",Date,Vehicle,Driver,Origin,Destination,Status')
        ->and(AuditLog::query()->sole()->new_values['record_count'])->toBe(0);
});

it('never flashes export file passwords into the session after a failed form submission', function () {
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);

    reportExportClient($this)->actingAs($user)
        ->from(route('reports'))
        ->post(route('reports.export.authorize'), reportExportPayload([
            'protected_file' => true,
            'export_password' => 'flash-secret-1',
            'export_password_confirmation' => 'flash-secret-2',
        ]))
        ->assertRedirect(route('reports'))
        ->assertSessionHasErrors('export_password');

    expect(session()->getOldInput())->not->toHaveKey('export_password')
        ->and(session()->getOldInput())->not->toHaveKey('export_password_confirmation')
        ->and(session()->getOldInput())->not->toHaveKey('current_password')
        ->and(json_encode(session()->all()))->not->toContain('flash-secret');
});

it('only accepts export requests as POST', function (string $route) {
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'active']);

    $this->actingAs($user)->getJson(route($route))->assertMethodNotAllowed();
})->with(['reports.export.authorize', 'reports.export.csv']);
