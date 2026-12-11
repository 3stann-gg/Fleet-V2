<?php

use App\Exceptions\ProtectedPdfUnavailableException;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\SecureReportPdfRenderer;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

const PRP_FILE_PASSWORD = 'Separate file secret 7';

function prpClient(TestCase $test): TestCase
{
    return $test
        ->withSession(['_token' => 'protected-pdf-test-token'])
        ->withHeader('X-CSRF-TOKEN', 'protected-pdf-test-token');
}

/** @param  array<string, mixed>  $overrides */
function prpPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'context' => 'reports',
        'format' => 'pdf',
        'report_type' => 'utilization',
        'protected_file' => true,
        'current_password' => 'password',
        'export_password' => PRP_FILE_PASSWORD,
        'export_password_confirmation' => PRP_FILE_PASSWORD,
        'filters' => ['date_range' => 'last30'],
    ], $overrides);
}

function prpVehicle(string $plate): int
{
    return DB::table('vehicles')->insertGetId([
        'plate_number' => $plate, 'vehicle_type' => 'Ambulance',
        'brand' => 'Synthetic', 'model' => 'Unit',
        'capacity' => 4, 'fuel_type' => 'Diesel', 'status' => 'Available',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/**
 * Fake qpdf: the encrypt step writes $written to the requested output path, and the
 * verification steps answer with the given exit code and encryption details.
 */
function prpFakeQpdf(string $written, int $requiresPasswordExit = 0, string $details = "R = 6\nSupplied password is user password\nstream encryption method: AESv3\nstring encryption method: AESv3\nfile encryption method: AESv3\n", int $encryptExit = 0): void
{
    Process::fake(function (PendingProcess $process) use ($written, $requiresPasswordExit, $details, $encryptExit) {
        $arguments = explode("\n", rtrim((string) $process->input, "\n"));

        if (in_array('--encrypt', $arguments, true)) {
            if ($encryptExit === 0) {
                File::put(end($arguments), $written);
            }

            return Process::result(exitCode: $encryptExit);
        }

        return in_array('--requires-password', $arguments, true)
            ? Process::result(exitCode: $requiresPasswordExit)
            : Process::result(output: $details);
    });
}

/** No per-request folder or PDF may survive the request. */
function prpWorkPathIsEmpty(): bool
{
    $path = config('secure_exports.protected_pdf.work_path');

    return ! File::isDirectory($path)
        || (File::directories($path) === [] && collect(File::files($path))->filter(
            fn ($file) => str_ends_with(strtolower($file->getFilename()), '.pdf')
        )->isEmpty());
}

beforeEach(function () {
    $this->workPath = storage_path('framework/testing/secure-pdf-'.bin2hex(random_bytes(6)));
    config([
        'secure_exports.protected_pdf.work_path' => $this->workPath,
        'secure_exports.protected_pdf.qpdf_binary' => 'qpdf-test-binary',
    ]);
    $this->dispatcher = User::factory()->create(['role' => 'dispatcher']);
});

afterEach(function () {
    File::deleteDirectory($this->workPath);
});

it('returns a verified AES-256 PDF without placing the password on the qpdf command line', function () {
    prpVehicle('SAFE-101');
    prpFakeQpdf('%PDF-2.0 synthetic-encrypted-bytes');

    $response = prpClient($this)->actingAs($this->dispatcher)
        ->post(route('reports.export.protected-pdf'), prpPayload());

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('fleet_utilization_report_'.now()->format('Y-m-d').'_protected.pdf');

    expect($response->getContent())->toBe('%PDF-2.0 synthetic-encrypted-bytes')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    Process::assertRanTimes(fn (PendingProcess $process) => $process->command === ['qpdf-test-binary', '@-'], 3);
    Process::assertRan(fn (PendingProcess $process) => str_contains((string) $process->input, '--bits=256')
        && str_contains((string) $process->input, '--user-password='.PRP_FILE_PASSWORD));
    Process::assertDidntRun(fn (PendingProcess $process) => str_contains((string) json_encode($process->command), PRP_FILE_PASSWORD));

    $audit = AuditLog::query()->latest('id')->firstOrFail();

    expect($audit->action)->toBe('Exported')
        ->and($audit->new_values['protected_file'])->toBeTrue()
        ->and($audit->new_values['encryption'])->toBe('AES-256 (PDF revision 6)')
        ->and($audit->new_values['generated_by'])->toBe('server')
        ->and($audit->new_values['record_count'])->toBe(1)
        ->and(json_encode($audit->getAttributes()))->not->toContain(PRP_FILE_PASSWORD)
        ->and(json_encode(session()->all()))->not->toContain(PRP_FILE_PASSWORD)
        ->and(prpWorkPathIsEmpty())->toBeTrue();
});

it('still exports when a concurrent request creates the work folder first', function () {
    prpVehicle('SAFE-505');
    prpFakeQpdf('%PDF-2.0 synthetic-encrypted-bytes');
    File::makeDirectory($this->workPath, 0700, true);

    // The folder exists, but this request checked just before a concurrent request created it.
    $pretendMissing = true;
    $racedCreations = 0;
    $realFilesystem = new Filesystem;
    File::partialMock()
        ->shouldReceive('isDirectory')
        ->andReturnUsing(function (string $path) use (&$pretendMissing, $realFilesystem): bool {
            return ($pretendMissing && $path === $this->workPath) ? false : $realFilesystem->isDirectory($path);
        })
        ->shouldReceive('makeDirectory')
        ->andReturnUsing(function (string $path, ...$options) use (&$pretendMissing, &$racedCreations, $realFilesystem): bool {
            if ($pretendMissing && $path === $this->workPath) {
                $pretendMissing = false;
                $racedCreations++;
            }

            return $realFilesystem->makeDirectory($path, ...$options);
        });

    $response = prpClient($this)->actingAs($this->dispatcher)
        ->post(route('reports.export.protected-pdf'), prpPayload());

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($racedCreations)->toBe(1)
        ->and($response->getContent())->toBe('%PDF-2.0 synthetic-encrypted-bytes')
        ->and(prpWorkPathIsEmpty())->toBeTrue();
});

it('encrypts with exactly the typed password, including spaces and non-ASCII characters', function (string $password) {
    prpFakeQpdf('%PDF-2.0 synthetic-encrypted-bytes');

    prpClient($this)->actingAs($this->dispatcher)
        ->post(route('reports.export.protected-pdf'), prpPayload([
            'export_password' => $password,
            'export_password_confirmation' => $password,
        ]))
        ->assertOk();

    Process::assertRan(fn (PendingProcess $process) => in_array('--user-password='.$password, explode("\n", (string) $process->input), true));
})->with([
    'surrounding spaces' => ['  spaced file secret  '],
    'non-ASCII' => ['Ñandú contraseña ₱ 2026'],
]);

it('never returns a file that qpdf left readable without a password', function (int $requiresPasswordExit, string $details) {
    prpFakeQpdf('%PDF-1.7 plaintext that must not leave the server', $requiresPasswordExit, $details);
    Log::spy();

    $response = prpClient($this)->actingAs($this->dispatcher)
        ->postJson(route('reports.export.protected-pdf'), prpPayload());

    $response->assertStatus(503)
        ->assertJsonPath('message', ProtectedPdfUnavailableException::MESSAGE);

    expect($response->getContent())->not->toContain('%PDF')
        ->and(AuditLog::query()->where('action', 'Exported')->count())->toBe(0)
        ->and(prpWorkPathIsEmpty())->toBeTrue();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'Protected PDF encryption failed.'
        && $context['stage'] !== '' && ! str_contains((string) json_encode($context), PRP_FILE_PASSWORD));
})->with([
    'not encrypted' => [2, ''],
    'encrypted but opens without a password' => [3, ''],
    'legacy RC4 encryption' => [0, "R = 3\nstream encryption method: RC4\nstring encryption method: RC4\nfile encryption method: RC4\n"],
    'chosen password does not open it' => [0, "R = 6\nSupplied password is owner password\nstream encryption method: AESv3\nstring encryption method: AESv3\nfile encryption method: AESv3\n"],
    'AES-128 encryption' => [0, "R = 4\nstream encryption method: AESv2\nstring encryption method: AESv2\nfile encryption method: AESv2\n"],
]);

it('fails closed when qpdf is missing or fails', function () {
    prpFakeQpdf('', encryptExit: 127);

    prpClient($this)->actingAs($this->dispatcher)
        ->postJson(route('reports.export.protected-pdf'), prpPayload())
        ->assertStatus(503)
        ->assertJsonPath('message', ProtectedPdfUnavailableException::MESSAGE);

    expect(AuditLog::query()->where('action', 'Exported')->count())->toBe(0)
        ->and(prpWorkPathIsEmpty())->toBeTrue();
});

it('rejects requests before any file is rendered', function (array $overrides, int $status, ?string $errorField) {
    Process::fake();

    $response = prpClient($this)->actingAs($this->dispatcher)
        ->postJson(route('reports.export.protected-pdf'), prpPayload($overrides));

    $response->assertStatus($status);

    if ($errorField !== null) {
        $response->assertJsonValidationErrors($errorField);
    }

    Process::assertNothingRan();

    expect(AuditLog::query()->where('module', 'Reports')->count())->toBe(0)
        ->and($response->getContent())->not->toContain(PRP_FILE_PASSWORD);
})->with([
    'no account password' => [['current_password' => null], 422, 'current_password'],
    'wrong account password' => [['current_password' => 'not-the-password'], 422, 'current_password'],
    'unprotected request' => [['protected_file' => false], 422, 'protected_file'],
    'short file password' => [['export_password' => 'short', 'export_password_confirmation' => 'short'], 422, 'export_password'],
    'mismatched file password' => [['export_password_confirmation' => 'Another secret 99'], 422, 'export_password'],
    'line break in file password' => [['export_password' => "Line\nbreak secret", 'export_password_confirmation' => "Line\nbreak secret"], 422, 'export_password'],
    'module page context' => [['context' => 'dispatch', 'report_type' => null], 404, null],
    'csv format' => [['format' => 'csv'], 404, null],
    'report type outside the role scope' => [['report_type' => 'fuel'], 403, null],
]);

it('denies roles without the export permission', function (string $role) {
    Process::fake();

    prpClient($this)->actingAs(User::factory()->create(['role' => $role]))
        ->postJson(route('reports.export.protected-pdf'), prpPayload())
        ->assertForbidden();

    Process::assertNothingRan();
})->with(['driver', 'department_head', 'it_admin', 'fleet_manager']);

it('keeps the protected download behind csrf and a request throttle', function () {
    $route = app('router')->getRoutes()->getByName('reports.export.protected-pdf');

    expect($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('web')
        ->and($route->gatherMiddleware())->toContain('throttle:10,1');
});

it('renders report rows as escaped text in the PDF source document', function () {
    $html = view('reports.secure-pdf', [
        'title' => 'Fleet Utilization Report',
        'generatedAt' => 'December 11, 2026 9:00 AM',
        'generatedBy' => 'Synthetic Dispatcher',
        'filterSummary' => [['label' => 'Period', 'value' => 'Last 30 Days']],
        'headers' => ['Vehicle', 'Cost'],
        'rows' => [['<script>alert(1)</script> UNIT-7', 1234.5]],
    ])->render();

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt; UNIT-7')
        ->and($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('1,234.50')
        ->and($html)->toContain('Period: Last 30 Days');
});

it('renders an unencrypted source PDF only for the encryption step', function () {
    $pdf = app(SecureReportPdfRenderer::class)->render(
        ['headers' => ['Metric', 'Value'], 'rows' => [['Total Vehicles', 3]]],
        'overview',
        ['date_range' => 'last7'],
        $this->dispatcher
    );

    expect($pdf)->toStartWith('%PDF-')
        ->and($pdf)->not->toContain('/Encrypt');
});

/*
| Acceptance against a real qpdf binary. Set FLEET_TEST_QPDF_BINARY to run it; the
| default suite skips it because qpdf is not installed on every developer machine.
*/
it('produces a file that real qpdf confirms is AES-256 and requires the password', function () {
    $binary = (string) getenv('FLEET_TEST_QPDF_BINARY');
    config(['secure_exports.protected_pdf.qpdf_binary' => $binary]);
    prpVehicle('ACCEPT-501');

    $response = prpClient($this)->actingAs($this->dispatcher)
        ->post(route('reports.export.protected-pdf'), prpPayload());

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $file = $this->workPath.'-accepted.pdf';
    File::put($file, $response->getContent());

    $qpdf = function (array $arguments) use ($binary): SymfonyProcess {
        $process = new SymfonyProcess([$binary, '@-']);
        $process->setInput(implode("\n", $arguments)."\n");
        $process->run();

        return $process;
    };

    try {
        $withoutPassword = $qpdf(['--check', $file]);
        $parametersWithoutPassword = $qpdf(['--show-encryption', $file]);
        $wrongPassword = $qpdf(['--check', '--password=Not the file password', $file]);
        $withPassword = $qpdf(['--check', '--password='.PRP_FILE_PASSWORD, $file]);
        $pages = $qpdf(['--json', '--json-key=pages', '--password='.PRP_FILE_PASSWORD, $file]);

        expect($qpdf(['--requires-password', $file])->getExitCode())->toBe(0)
            ->and($withoutPassword->getExitCode())->toBe(2)
            ->and($wrongPassword->getExitCode())->toBe(2)
            ->and($withPassword->getExitCode())->toBe(0)
            ->and($withPassword->getOutput())->toMatch('/^R = 6\r?$/m')
            ->and($withPassword->getOutput())->toMatch('/^file encryption method: AESv3\r?$/m')
            ->and($withPassword->getOutput())->toMatch('/^Supplied password is user password\r?$/m')
            ->and($parametersWithoutPassword->getOutput())->toContain('Incorrect password supplied')
            ->and($parametersWithoutPassword->getOutput())->not->toContain(PRP_FILE_PASSWORD)
            ->and($pages->getExitCode())->toBe(0)
            ->and(count(json_decode($pages->getOutput(), true)['pages']))->toBeGreaterThanOrEqual(1)
            ->and($response->getContent())->not->toContain('ACCEPT-501')
            ->and(prpWorkPathIsEmpty())->toBeTrue();
    } finally {
        File::delete($file);
    }
})->skip(fn () => ! is_file((string) getenv('FLEET_TEST_QPDF_BINARY')), 'Set FLEET_TEST_QPDF_BINARY to a qpdf executable to run the AES-256 acceptance test.');
