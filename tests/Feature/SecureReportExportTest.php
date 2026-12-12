<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

function secureExportClient(TestCase $test): TestCase
{
    return $test
        ->withSession(['_token' => 'secure-export-test-token'])
        ->withHeader('X-CSRF-TOKEN', 'secure-export-test-token');
}

function secureExportPayload(array $overrides = []): array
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

it('denies unauthenticated secure export requests', function () {
    secureExportClient($this)->postJson(route('reports.export.authorize'), secureExportPayload())
        ->assertUnauthorized();
});

it('denies roles without reports export permission', function (string $role) {
    $user = User::factory()->create(['role' => $role]);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload())
        ->assertForbidden();
})->with(['driver', 'department_head', 'it_admin', 'fleet_manager']);

it('allows finalized authorized roles to confirm permitted exports', function (string $role, string $reportType) {
    $user = User::factory()->create(['role' => $role]);

    $response = secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload(['report_type' => $reportType]));

    $response
        ->assertOk()
        ->assertJsonPath('authorized', true)
        ->assertJsonPath('expires_in', 300);

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    ['dispatcher', 'overview'],
    ['maintenance', 'overview'],
    ['dispatcher', 'trips'],
    ['maintenance', 'maintenance'],
    ['maintenance', 'fuel'],
]);

it('rejects an incorrect current password without an audit record', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'current_password' => 'incorrect-password',
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.current_password.0', 'Password confirmation failed.');

    expect(AuditLog::query()->count())->toBe(0);
});

it('does not accept another users password or a manipulated user id', function () {
    $user = User::factory()->create([
        'role' => 'dispatcher',
        'password' => Hash::make('own-password'),
    ]);
    $other = User::factory()->create([
        'role' => 'dispatcher',
        'password' => Hash::make('other-password'),
    ]);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'current_password' => 'other-password',
            'user_id' => $other->id,
        ]))
        ->assertUnprocessable();
});

it('denies inactive accounts', function () {
    $user = User::factory()->create(['role' => 'dispatcher', 'status' => 'inactive']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload())
        ->assertForbidden();
});

it('requires a current password when no recent confirmation exists', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload(['current_password' => null]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.current_password.0', 'Password confirmation failed.');
});

it('reuses confirmation for five minutes and rejects an expired timestamp', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload())
        ->assertOk();

    secureExportClient($this)->postJson(route('reports.export.authorize'), secureExportPayload(['current_password' => null]))
        ->assertOk();

    $this->withSession(['secure_report_export_confirmed_at' => now()->subSeconds(301)->timestamp])
        ->postJson(route('reports.export.authorize'), secureExportPayload(['current_password' => null]))
        ->assertUnprocessable();
});

it('rate limits repeated failed password confirmation attempts', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    foreach (range(1, 5) as $attempt) {
        secureExportClient($this)->actingAs($user)
            ->postJson(route('reports.export.authorize'), secureExportPayload([
                'current_password' => "wrong-{$attempt}",
            ]))
            ->assertUnprocessable();
    }

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload(['current_password' => 'still-wrong']))
        ->assertTooManyRequests();
});

it('rejects report types outside the authorized role scope', function () {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), secureExportPayload(['report_type' => 'maintenance']))
        ->assertForbidden();
});

it('preserves stricter module access for non reports exports', function () {
    $maintenance = User::factory()->create(['role' => 'maintenance']);

    secureExportClient($this)->actingAs($maintenance)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'context' => 'dispatch',
            'report_type' => null,
        ]))
        ->assertForbidden();
});

it('rejects file-password mismatch before export', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'protected_file' => true,
            'export_password' => 'separate-secret',
            'export_password_confirmation' => 'different-secret',
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.export_password.0', 'Export file passwords do not match.');
});

it('honestly rejects protected csv when encrypted zip is unavailable', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'format' => 'csv',
            'protected_file' => true,
            'export_password' => 'separate-secret',
            'export_password_confirmation' => 'separate-secret',
        ]))
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.protected_file.0',
            'Protected export is not available for this format on the current server configuration.'
        );
});

it('fails closed on a protected PDF instead of authorizing weak browser encryption', function (string $context, ?string $reportType, string $message) {
    $user = User::factory()->create(['role' => 'dispatcher']);

    $response = secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'context' => $context,
            'report_type' => $reportType,
            'format' => 'pdf',
            'protected_file' => true,
            'export_password' => 'separate-secret',
            'export_password_confirmation' => 'separate-secret',
        ]));

    $response->assertUnprocessable()
        ->assertJsonPath('errors.protected_file.0', $message);

    expect($response->getContent())->not->toContain('separate-secret')
        ->and(AuditLog::query()->where('module', 'Reports')->count())->toBe(0)
        ->and(session()->has('secure_report_export_confirmed_at'))->toBeFalse()
        ->and(json_encode(session()->all()))->not->toContain('separate-secret');
})->with([
    'reports, which use the protected download' => ['reports', 'overview', 'Password-protected report PDFs are created by the protected PDF download. No file was created.'],
    'route planning module' => ['route_planning', null, 'Password-protected PDF is available from Reports & Analytics, where the server creates and encrypts the file. No file was created.'],
]);

it('still authorizes an unprotected PDF after the protected attempt is refused', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'format' => 'pdf',
            'protected_file' => true,
            'export_password' => 'separate-secret',
            'export_password_confirmation' => 'separate-secret',
        ]))
        ->assertUnprocessable();

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload(['format' => 'pdf']))
        ->assertOk()
        ->assertJsonPath('authorized', true);

    expect(AuditLog::query()->latest('id')->firstOrFail()->new_values['protected_file'])->toBeFalse();
});

it('logs successful authorization without account or export passwords', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'filters' => [
                'date_range' => 'custom',
                'start_date' => '2026-10-01',
                'end_date' => '2026-10-08',
                'department' => 'Emergency',
            ],
        ]))
        ->assertOk();

    $audit = AuditLog::query()->latest('id')->firstOrFail();
    $encoded = json_encode($audit->toArray());

    // Authorization is recorded as such: the PDF is built in the browser, so the server cannot claim it was exported.
    expect($audit->action)->toBe('Export Authorized')
        ->and($audit->new_values['stage'])->toBe('authorized')
        ->and($audit->new_values['generated_by'])->toBe('browser')
        ->and($audit->new_values['format'])->toBe('pdf')
        ->and($audit->new_values['report_type'])->toBe('overview')
        ->and($audit->new_values['filters']['department'])->toBe('Emergency')
        ->and($audit->new_values['protected_file'])->toBeFalse()
        ->and($encoded)->not->toContain('password')
        ->and($encoded)->not->toContain('separate-secret');
});

it('does not support password-bearing get requests', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->getJson(route('reports.export.authorize', ['current_password' => 'password']))
        ->assertMethodNotAllowed();
});

it('requires confirmation before a direct csv download', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.csv'), secureExportPayload([
            'format' => 'csv',
            'current_password' => null,
        ]))
        ->assertUnprocessable();
});

it('downloads a scoped filtered csv and logs its record count', function () {
    $user = User::factory()->create(['role' => 'dispatcher']);
    $now = now();
    $selectedId = DB::table('vehicles')->insertGetId([
        'plate_number' => 'SAFE-101', 'vehicle_type' => 'Ambulance',
        'brand' => 'Selected', 'model' => 'Unit',
        'capacity' => 4, 'fuel_type' => 'Diesel', 'status' => 'Available',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::table('vehicles')->insert([
        'plate_number' => 'HIDE-202', 'vehicle_type' => 'SUV',
        'brand' => 'Excluded', 'model' => 'Unit',
        'capacity' => 4, 'fuel_type' => 'Gasoline', 'status' => 'Available',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $response = secureExportClient($this)->actingAs($user)
        ->post(route('reports.export.csv'), secureExportPayload([
            'format' => 'csv',
            'report_type' => 'utilization',
            'filters' => ['date_range' => 'last30', 'vehicle_id' => $selectedId],
        ]));

    $response->assertOk()
        ->assertDownload('fleet_utilization_report_'.now()->format('Y-m-d').'.csv');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $content = $response->streamedContent();

    expect($content)->toContain('SAFE-101')
        ->and($content)->not->toContain('HIDE-202')
        ->and(AuditLog::query()->latest('id')->firstOrFail()->new_values['record_count'])->toBe(1);
});

it('keeps csrf middleware on every secure export route', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array($route->getName(), [
            'reports.export.authorize',
            'reports.export.csv',
            'reports.export.protected-pdf',
        ], true));

    expect($routes)->toHaveCount(3);

    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('web');
    }
});

it('refuses every module export that would carry patient or driver personal details', function (string $context, string $format, string $reportName) {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);

    $response = secureExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'context' => $context,
            'format' => $format,
            'report_type' => null,
        ]));

    $response->assertUnprocessable()
        ->assertJsonPath('errors.format.0', fn (string $message): bool => str_contains($message, 'No file was created.')
            && str_contains($message, "Reports & Analytics offers a password-protected {$reportName} report"));

    expect(AuditLog::query()->count())->toBe(0)
        ->and(session()->has('secure_report_export_confirmed_at'))->toBeFalse();
})->with([
    'reservations print' => ['reservations', 'print', 'Reservations'],
    'reservations pdf' => ['reservations', 'pdf', 'Reservations'],
    'reservations excel' => ['reservations', 'excel', 'Reservations'],
    'dispatch print' => ['dispatch', 'print', 'Trips'],
    'dispatch pdf' => ['dispatch', 'pdf', 'Trips'],
    'dispatch excel' => ['dispatch', 'excel', 'Trips'],
    'drivers print' => ['drivers', 'print', 'Driver Performance'],
    'drivers pdf' => ['drivers', 'pdf', 'Driver Performance'],
    'drivers excel' => ['drivers', 'excel', 'Driver Performance'],
]);

it('refuses confidential module exports even inside an active export confirmation', function () {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);

    secureExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), secureExportPayload(['format' => 'print']))
        ->assertOk();

    secureExportClient($this)->actingAs($dispatcher)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'context' => 'reservations',
            'format' => 'excel',
            'report_type' => null,
            'current_password' => null,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('format');

    expect(AuditLog::query()->where('module', 'Reports')->count())->toBe(1);
});

it('keeps authorizing module exports without patient or driver personal details', function (string $role, string $context) {
    $user = User::factory()->create(['role' => $role]);

    secureExportClient($this)->actingAs($user)
        ->postJson(route('reports.export.authorize'), secureExportPayload([
            'context' => $context,
            'format' => 'excel',
            'report_type' => null,
        ]))
        ->assertOk();
})->with([
    'dispatcher vehicles' => ['dispatcher', 'vehicles'],
    'dispatcher route planning' => ['dispatcher', 'route_planning'],
    'maintenance maintenance' => ['maintenance', 'maintenance'],
    'maintenance fuel' => ['maintenance', 'fuel'],
    'maintenance cost analysis' => ['maintenance', 'cost_analysis'],
]);

it('shows the confidential module export menus as unavailable without loading browser file generators', function (string $route, string $script, string $reportName) {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);

    $this->actingAs($dispatcher)->get(route($route))
        ->assertOk()
        ->assertSee('Exports are unavailable here because', false)
        ->assertSee("Reports &amp; Analytics &rarr; {$reportName}", false)
        ->assertDontSee($script, false)
        ->assertDontSee('jspdf', false)
        ->assertDontSee('xlsx.full.min.js', false);
})->with([
    'reservations' => ['reservation.index', 'reservation-export.js', 'Reservations'],
    'dispatch' => ['dispatch', 'dispatch-export.js', 'Trips'],
    'drivers' => ['driver', 'driver-export.js', 'Driver Performance'],
]);
