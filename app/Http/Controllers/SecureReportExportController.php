<?php

namespace App\Http\Controllers;

use App\Exceptions\ProtectedPdfUnavailableException;
use App\Http\Requests\SecureReportExportRequest;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\ProtectedPdfEncryptionService;
use App\Services\SecureReportCsvExportService;
use App\Services\SecureReportPdfRenderer;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SecureReportExportController extends Controller
{
    private const CONFIRMATION_SECONDS = 300;

    private const MAX_FAILED_ATTEMPTS = 5;

    private const CONFIRMED_AT_SESSION_KEY = 'secure_report_export_confirmed_at';

    private const CONFIRMED_USER_SESSION_KEY = 'secure_report_export_confirmed_user';

    private const PROTECTED_PDF_REPORTS_ONLY = 'Password-protected PDF is available from Reports & Analytics, where the server creates and encrypts the file. No file was created.';

    private const PROTECTED_PDF_USE_DOWNLOAD = 'Password-protected report PDFs are created by the protected PDF download. No file was created.';

    /**
     * Module pages whose print, PDF and Excel files would carry confidential details (patient
     * names, contact numbers, employee IDs, licence numbers). The browser builds those files
     * without encryption, so they are not offered at all. Records stay viewable on screen.
     *
     * @var array<string, string>
     */
    public const CONFIDENTIAL_MODULE_EXPORTS = [
        'reservations' => 'Reservation exports are unavailable because they contain patient names and contact numbers, and this page can only create unprotected files. No file was created. Reports & Analytics offers a password-protected Reservations report that does not include patient details.',
        'dispatch' => 'Dispatch exports are unavailable because they contain patient names and contact numbers, and this page can only create unprotected files. No file was created. Reports & Analytics offers a password-protected Trips report that does not include patient details.',
        'drivers' => 'Driver exports are unavailable because they contain employee IDs, licence numbers and contact details, and this page can only create unprotected files. No file was created. Reports & Analytics offers a password-protected Driver Performance report that does not include these details.',
    ];

    public function __construct(
        public SecureReportCsvExportService $csvExporter,
        public SecureReportPdfRenderer $pdfRenderer,
        public ProtectedPdfEncryptionService $pdfEncryptor,
    ) {}

    public function authorizeExport(SecureReportExportRequest $request): JsonResponse
    {
        $user = $request->user();

        abort_if($user?->status === 'inactive', 403);

        $validated = $request->validated();
        $this->authorizeContext(
            $validated['context'],
            $validated['report_type'] ?? null,
            $user
        );

        if (array_key_exists($validated['context'], self::CONFIDENTIAL_MODULE_EXPORTS)) {
            throw ValidationException::withMessages([
                'format' => self::CONFIDENTIAL_MODULE_EXPORTS[$validated['context']],
            ]);
        }

        /*
        | The browser never encrypts files: jsPDF protection is RC4 40-bit and opens without
        | the file password. Protected report PDFs come from downloadProtectedPdf(); every
        | other protected request fails closed rather than being downgraded.
        */
        if ($validated['protected_file']) {
            throw ValidationException::withMessages([
                'protected_file' => match (true) {
                    $validated['format'] !== 'pdf' => 'Protected export is not available for this format on the current server configuration.',
                    $validated['context'] === 'reports' => self::PROTECTED_PDF_USE_DOWNLOAD,
                    default => self::PROTECTED_PDF_REPORTS_ONLY,
                },
            ]);
        }

        $confirmation = $this->ensureConfirmed($request, $validated);
        $filters = $this->scopedFilters($validated['filters'] ?? [], $user);

        AuditLogService::log(
            module: 'Reports',
            action: 'Export Authorized',
            description: sprintf(
                '%s export authorized for %s. The file is generated in the browser; the server does not confirm that it was created, downloaded or printed.',
                strtoupper($validated['format']),
                str_replace('_', ' ', $validated['report_type'] ?? $validated['context'])
            ),
            newValues: [
                'format' => $validated['format'],
                'context' => $validated['context'],
                'report_type' => $validated['report_type'] ?? $validated['context'],
                'filters' => $filters,
                'protected_file' => $validated['protected_file'],
                'stage' => 'authorized',
                'generated_by' => 'browser',
                'confirmation' => $confirmation,
            ]
        );

        return response()
            ->json([
                'authorized' => true,
                'expires_in' => self::CONFIRMATION_SECONDS,
            ])
            ->withHeaders([
                'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
                'Pragma' => 'no-cache',
            ]);
    }

    public function downloadCsv(SecureReportExportRequest $request): StreamedResponse
    {
        $user = $request->user();

        abort_if($user?->status === 'inactive', 403);

        $validated = $request->validated();
        abort_unless(
            $validated['context'] === 'reports' && $validated['format'] === 'csv',
            404
        );
        $this->authorizeContext('reports', $validated['report_type'] ?? null, $user);

        if ($validated['protected_file']) {
            throw ValidationException::withMessages([
                'protected_file' => 'Protected export is not available for this format on the current server configuration.',
            ]);
        }

        $confirmation = $this->ensureConfirmed($request, $validated);
        $filters = $this->scopedFilters($validated['filters'] ?? [], $user);
        $sources = app(ReportController::class)
            ->data($request)
            ->getData(true);
        $export = $this->csvExporter->build(
            $sources,
            $validated['report_type'],
            $filters
        );
        $filename = sprintf(
            'fleet_%s_report_%s.csv',
            str_replace('-', '_', $validated['report_type']),
            now()->format('Y-m-d')
        );

        AuditLogService::log(
            module: 'Reports',
            action: 'Exported',
            description: sprintf(
                'CSV report file generated by the server for %s. Saving the file on the user device is not confirmed.',
                str_replace('_', ' ', $validated['report_type'])
            ),
            newValues: [
                'format' => 'csv',
                'context' => 'reports',
                'report_type' => $validated['report_type'],
                'filters' => $filters,
                'record_count' => count($export['rows']),
                'protected_file' => false,
                'stage' => 'server_file_generated',
                'generated_by' => 'server',
                'confirmation' => $confirmation,
            ]
        );

        return response()->streamDownload(function () use ($export): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                return;
            }

            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $export['headers']);

            foreach ($export['rows'] as $row) {
                fputcsv($output, array_map($this->sanitizeCsvCell(...), $row));
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Export-Confirmation-Expires-In' => (string) self::CONFIRMATION_SECONDS,
        ]);
    }

    /**
     * Render the report rows on the server and return them only as an AES-256 (R6)
     * encrypted PDF. If encryption or its verification fails, no file is returned.
     */
    public function downloadProtectedPdf(SecureReportExportRequest $request): Response|JsonResponse
    {
        $user = $request->user();

        abort_if($user?->status === 'inactive', 403);

        $validated = $request->validated();
        abort_unless(
            $validated['context'] === 'reports' && $validated['format'] === 'pdf',
            404
        );
        $this->authorizeContext('reports', $validated['report_type'] ?? null, $user);

        if (! $validated['protected_file']) {
            throw ValidationException::withMessages([
                'protected_file' => 'This download creates password-protected PDFs only.',
            ]);
        }

        $confirmation = $this->ensureConfirmed($request, $validated);
        $filters = $this->scopedFilters($validated['filters'] ?? [], $user);
        $sources = app(ReportController::class)
            ->data($request)
            ->getData(true);
        $export = $this->csvExporter->build(
            $sources,
            $validated['report_type'],
            $filters
        );

        try {
            $pdf = $this->pdfEncryptor->encrypt(
                $this->pdfRenderer->render($export, $validated['report_type'], $filters, $user),
                $validated['export_password']
            );
        } catch (ProtectedPdfUnavailableException $exception) {
            return response()
                ->json(['message' => $exception->getMessage()], 503)
                ->withHeaders(['Cache-Control' => 'no-store, no-cache, must-revalidate, private']);
        }

        AuditLogService::log(
            module: 'Reports',
            action: 'Exported',
            description: sprintf(
                'Password-protected PDF (AES-256) generated by the server for %s. Saving the file on the user device is not confirmed.',
                str_replace('_', ' ', $validated['report_type'])
            ),
            newValues: [
                'format' => 'pdf',
                'context' => 'reports',
                'report_type' => $validated['report_type'],
                'filters' => $filters,
                'record_count' => count($export['rows']),
                'protected_file' => true,
                'encryption' => 'AES-256 (PDF revision 6)',
                'stage' => 'server_file_generated',
                'generated_by' => 'server',
                'confirmation' => $confirmation,
            ]
        );

        $filename = sprintf(
            'fleet_%s_report_%s_protected.pdf',
            str_replace('-', '_', $validated['report_type']),
            now()->format('Y-m-d')
        );

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($pdf),
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Export-Confirmation-Expires-In' => (string) self::CONFIRMATION_SECONDS,
        ]);
    }

    private function confirmCurrentPassword(
        SecureReportExportRequest $request,
        string $password
    ): void {
        $key = $this->rateLimitKey($request);

        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILED_ATTEMPTS)) {
            throw new HttpResponseException(response()->json([
                'message' => 'Password confirmation failed. Please wait before trying again.',
                'errors' => [
                    'current_password' => [
                        'Password confirmation failed. Please wait before trying again.',
                    ],
                ],
            ], 429));
        }

        if ($password === '' || ! Hash::check($password, $request->user()->password)) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([
                'current_password' => 'Password confirmation failed.',
            ]);
        }

        RateLimiter::clear($key);
        $request->session()->put([
            self::CONFIRMED_AT_SESSION_KEY => now()->timestamp,
            self::CONFIRMED_USER_SESSION_KEY => $request->user()->getAuthIdentifier(),
        ]);
    }

    /**
     * Reuse a recent confirmation by the same user in this session, or verify the
     * current account password. Returns how the confirmation was satisfied.
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensureConfirmed(SecureReportExportRequest $request, array $validated): string
    {
        if ($this->hasRecentConfirmation($request)) {
            return 'reused';
        }

        $this->confirmCurrentPassword(
            $request,
            (string) ($validated['current_password'] ?? '')
        );

        return 'verified';
    }

    /**
     * A confirmation counts only within its window, in the session that made it,
     * and for the user who made it.
     */
    private function hasRecentConfirmation(SecureReportExportRequest $request): bool
    {
        $session = $request->session();
        $confirmedAt = (int) $session->get(self::CONFIRMED_AT_SESSION_KEY, 0);
        $confirmedUser = $session->get(self::CONFIRMED_USER_SESSION_KEY);

        if ($confirmedUser === null
            || (string) $confirmedUser !== (string) $request->user()->getAuthIdentifier()) {
            return false;
        }

        return $confirmedAt > 0
            && now()->timestamp - $confirmedAt < self::CONFIRMATION_SECONDS;
    }

    /**
     * Keep a department head's export inside their own department, whatever the request asked for.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function scopedFilters(array $filters, User $user): array
    {
        if ($user->hasRole('department_head')) {
            $filters['department'] = $user->department;
        }

        return $filters;
    }

    private function rateLimitKey(SecureReportExportRequest $request): string
    {
        return sprintf(
            'secure-report-export:%s:%s',
            $request->user()->getAuthIdentifier(),
            $request->ip()
        );
    }

    private function authorizeContext(
        string $context,
        ?string $reportType,
        User $user
    ): void {
        $module = match ($context) {
            'vehicles' => 'vehicles',
            'drivers' => 'drivers',
            'dispatch' => 'dispatch',
            'reservations' => 'reservations',
            'maintenance' => 'maintenance',
            'fuel' => 'fuel',
            'route_planning' => 'route_planning',
            'cost_analysis' => 'cost_analysis',
            default => 'reports',
        };

        abort_unless($user->canViewModule($module), 403);

        if ($context !== 'reports') {
            return;
        }

        $allowedTypes = match ($user->role) {
            'dispatcher' => ['overview', 'utilization', 'trips', 'reservations', 'drivers'],
            'maintenance' => ['overview', 'utilization', 'maintenance', 'fuel'],
            default => ['overview', 'utilization', 'trips', 'reservations', 'maintenance', 'fuel', 'drivers'],
        };

        abort_unless(in_array($reportType, $allowedTypes, true), 403);
    }

    private function sanitizeCsvCell(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) === 1
            ? "'{$value}"
            : $value;
    }
}
