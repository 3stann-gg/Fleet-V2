<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SecureReportExportRequest extends FormRequest
{
    /**
     * Report types offered by the Reports & Analytics module.
     *
     * @var list<string>
     */
    public const REPORT_TYPES = [
        'overview', 'utilization', 'trips', 'reservations',
        'maintenance', 'fuel', 'drivers',
    ];

    /**
     * Official export formats for Reports & Analytics. Its "Export CSV" button
     * uses the server-generated CSV; the browser-built Excel workflows belong
     * to the other modules only.
     *
     * @var list<string>
     */
    public const REPORT_FORMATS = ['print', 'pdf', 'csv'];

    /**
     * Export formats offered by the other module pages.
     *
     * @var list<string>
     */
    public const MODULE_FORMATS = ['print', 'pdf', 'excel'];

    /**
     * Date ranges offered by the Reports & Analytics filters.
     *
     * @var list<string>
     */
    public const REPORT_DATE_RANGES = [
        'today', 'last7', 'last30', 'thisMonth', 'lastMonth', 'thisYear', 'custom',
    ];

    /**
     * Date ranges offered by other module filters (Cost Analysis adds this quarter).
     *
     * @var list<string>
     */
    public const MODULE_DATE_RANGES = [
        'today', 'last7', 'last30', 'thisMonth', 'lastMonth', 'thisQuarter', 'thisYear', 'custom',
    ];

    public function authorize(): bool
    {
        return $this->user()?->hasPermission('reports.export') === true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isReportsContext = $this->input('context') === 'reports';

        return [
            'current_password' => ['nullable', 'string', 'max:1024'],
            'context' => [
                'required',
                Rule::in([
                    'vehicles', 'drivers', 'dispatch', 'reservations',
                    'maintenance', 'fuel', 'route_planning',
                    'cost_analysis', 'reports',
                ]),
            ],
            'format' => [
                'required',
                Rule::in($isReportsContext ? self::REPORT_FORMATS : self::MODULE_FORMATS),
            ],
            'report_type' => [
                'nullable', 'required_if:context,reports', 'string', 'max:50',
                Rule::in(self::REPORT_TYPES),
            ],
            'protected_file' => ['required', 'boolean'],
            'export_password' => [
                'nullable', 'required_if:protected_file,true', 'string',
                'min:8', 'max:1024', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/',
            ],
            'filters' => [
                'nullable',
                'array:date_range,start_date,end_date,date,vehicle_id,vehicle_type,powertrain,department,driver_id,status,priority',
            ],
            'filters.date_range' => [
                'nullable', 'string',
                Rule::in($isReportsContext ? self::REPORT_DATE_RANGES : self::MODULE_DATE_RANGES),
            ],
            'filters.start_date' => ['nullable', 'required_if:filters.date_range,custom', 'date'],
            'filters.end_date' => ['nullable', 'required_if:filters.date_range,custom', 'date', 'after_or_equal:filters.start_date'],
            'filters.date' => ['nullable', 'date'],
            'filters.vehicle_id' => ['nullable', 'integer'],
            'filters.vehicle_type' => ['nullable', 'string', 'max:100'],
            'filters.powertrain' => ['nullable', 'string', 'max:100'],
            'filters.department' => ['nullable', 'string', 'max:120'],
            'filters.driver_id' => ['nullable', 'integer'],
            'filters.status' => ['nullable', 'string', 'max:100'],
            'filters.priority' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'export_password.confirmed' => 'Export file passwords do not match.',
            'export_password.min' => 'The export file password must be at least 8 characters.',
            'export_password.not_regex' => 'The export file password cannot contain line breaks or other control characters.',
            'format.in' => 'This export format is not supported here.',
            'report_type.in' => 'This report type is not supported.',
            'filters.date_range.in' => 'This date range is not supported.',
        ];
    }
}
