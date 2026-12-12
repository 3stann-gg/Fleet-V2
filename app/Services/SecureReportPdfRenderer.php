<?php

namespace App\Services;

use App\Exceptions\ProtectedPdfUnavailableException;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * Renders the server-built Reports & Analytics rows (the same rows as the CSV export)
 * into an unencrypted PDF. The result must go through ProtectedPdfEncryptionService
 * before it leaves the server.
 */
class SecureReportPdfRenderer
{
    /** @var array<string, string> */
    public const REPORT_TITLES = [
        'overview' => 'Overview',
        'utilization' => 'Fleet Utilization',
        'trips' => 'Trip & Dispatch',
        'reservations' => 'Reservations',
        'maintenance' => 'Maintenance',
        'fuel' => 'Fuel & Cost',
        'drivers' => 'Driver Performance',
    ];

    /** @var array<string, string> */
    private const DATE_RANGES = [
        'today' => 'Today',
        'last7' => 'Last 7 Days',
        'last30' => 'Last 30 Days',
        'thisMonth' => 'This Month',
        'lastMonth' => 'Last Month',
        'thisYear' => 'This Year',
    ];

    /**
     * @param  array{headers: array<int, string>, rows: array<int, array<int, mixed>>}  $export
     * @param  array<string, mixed>  $filters
     */
    public function render(array $export, string $reportType, array $filters, User $user): string
    {
        $title = (self::REPORT_TITLES[$reportType] ?? 'Fleet').' Report';
        $html = view('reports.secure-pdf', [
            'title' => $title,
            'generatedAt' => now()->format('F j, Y g:i A'),
            'generatedBy' => $user->name,
            'filterSummary' => $this->filterSummary($filters),
            'headers' => $export['headers'],
            'rows' => $export['rows'],
        ])->render();

        $dompdf = new Dompdf($this->options());
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $dompdf->addInfo('Title', $title);
        $dompdf->addInfo('Creator', config('app.name'));

        return (string) $dompdf->output();
    }

    /**
     * Remote fetching, scripts and inline PHP are off, and file access is confined to the
     * bundled fonts: the report HTML is built from escaped values and needs nothing else.
     */
    private function options(): Options
    {
        $fontDirectory = base_path('vendor/dompdf/dompdf/lib/fonts');
        $scratch = (string) config('secure_exports.protected_pdf.work_path');

        // Concurrent first exports may both try to create the folder; only its absence afterwards is a failure.
        if (! File::isDirectory($scratch) && ! File::makeDirectory($scratch, 0700, true, true) && ! File::isDirectory($scratch)) {
            throw new ProtectedPdfUnavailableException('render_work_directory');
        }

        return new Options([
            'isRemoteEnabled' => false,
            'isJavascriptEnabled' => false,
            'isPhpEnabled' => false,
            'chroot' => [$fontDirectory],
            'fontDir' => $fontDirectory,
            'fontCache' => $scratch,
            'tempDir' => $scratch,
            'defaultFont' => 'DejaVu Sans',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{label: string, value: string}>
     */
    private function filterSummary(array $filters): array
    {
        $range = $filters['date_range'] ?? 'last30';
        $summary = [[
            'label' => 'Period',
            'value' => $range === 'custom'
                ? sprintf('%s to %s', $filters['start_date'] ?? '', $filters['end_date'] ?? '')
                : (self::DATE_RANGES[$range] ?? 'Last 30 Days'),
        ]];

        foreach (['department' => 'Department', 'vehicle_id' => 'Vehicle ID', 'driver_id' => 'Driver ID', 'vehicle_type' => 'Vehicle type', 'powertrain' => 'Powertrain', 'status' => 'Status', 'priority' => 'Priority'] as $key => $label) {
            $value = $filters[$key] ?? null;

            if ($value !== null && $value !== '' && $value !== 'all') {
                $summary[] = ['label' => $label, 'value' => (string) $value];
            }
        }

        return $summary;
    }
}
