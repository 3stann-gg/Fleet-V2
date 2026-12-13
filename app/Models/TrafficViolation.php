<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TrafficViolation extends Model
{
    use HasFactory;

    public const TYPE_LABELS = [
        'speeding' => 'Speeding', 'illegal_parking' => 'Illegal Parking',
        'traffic_signal_violation' => 'Traffic Signal Violation', 'reckless_driving' => 'Reckless Driving',
        'registration_document_issue' => 'Registration / Document Issue', 'license_document_issue' => 'License / Document Issue',
        'vehicle_equipment_issue' => 'Vehicle Equipment Issue', 'route_restriction' => 'Route Restriction',
        'loading_unloading_violation' => 'Loading / Unloading Violation', 'other' => 'Other',
    ];

    public const RESPONSIBILITY_LABELS = [
        'under_review' => 'Under Review', 'driver' => 'Driver', 'hospital_fleet' => 'Hospital / Fleet',
        'shared' => 'Shared', 'other' => 'Other',
    ];

    public const STATUS_LABELS = [
        'reported' => 'Reported', 'under_review' => 'Under Review', 'contested' => 'Contested',
        'for_settlement' => 'For Settlement', 'settled' => 'Settled', 'dismissed' => 'Dismissed', 'closed' => 'Closed',
    ];

    public const PAYMENT_STATUS_LABELS = [
        'not_applicable' => 'Not Applicable', 'unpaid' => 'Unpaid', 'partially_paid' => 'Partially Paid',
        'paid' => 'Paid', 'waived' => 'Waived',
    ];

    public const RESOLVED_STATUSES = ['settled', 'dismissed', 'closed'];

    public const METHOD_ON_SITE = 'on_site';

    public const METHOD_NCAP = 'ncap';

    public const APPREHENSION_METHOD_LABELS = [
        self::METHOD_ON_SITE => 'On-site Citation',
        self::METHOD_NCAP => 'NCAP Notice (No Contact Apprehension)',
    ];

    /** Notice fields that only an NCAP record may hold. */
    public const NCAP_FIELDS = [
        'notice_number', 'notice_date', 'notice_received_date', 'notice_plate_number',
        'contest_deadline', 'contest_filed_date',
    ];

    protected $fillable = [
        'citation_number', 'violation_date', 'violation_time', 'location', 'issuing_agency', 'violation_type',
        'apprehension_method', 'notice_number', 'notice_date', 'notice_received_date', 'notice_plate_number',
        'contest_deadline', 'contest_filed_date',
        'description', 'notes', 'driver_id', 'vehicle_id', 'dispatch_id', 'trip_log_id', 'reservation_id',
        'responsibility', 'responsibility_notes', 'status', 'fine_amount', 'due_date', 'payment_status',
        'payment_date', 'payment_reference', 'settlement_notes', 'reported_by', 'reviewed_by', 'reviewed_at',
        'resolved_at', 'archived_at', 'archived_by',
    ];

    protected $attributes = [
        'responsibility' => 'under_review', 'status' => 'reported', 'payment_status' => 'not_applicable',
        'apprehension_method' => self::METHOD_ON_SITE,
    ];

    protected $appends = ['violation_type_label', 'responsibility_label', 'status_label', 'payment_status_label', 'apprehension_method_label'];

    protected function casts(): array
    {
        return [
            'violation_date' => 'date:Y-m-d', 'fine_amount' => 'decimal:2',
            'due_date' => 'date:Y-m-d', 'payment_date' => 'date:Y-m-d', 'reviewed_at' => 'datetime',
            'notice_date' => 'date:Y-m-d', 'notice_received_date' => 'date:Y-m-d',
            'contest_deadline' => 'date:Y-m-d', 'contest_filed_date' => 'date:Y-m-d',
            'resolved_at' => 'datetime', 'archived_at' => 'datetime',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function dispatch(): BelongsTo
    {
        return $this->belongsTo(Dispatch::class);
    }

    public function tripLog(): BelongsTo
    {
        return $this->belongsTo(TripLog::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function getViolationTypeLabelAttribute(): string
    {
        return $this->resolveLabel('violation_type', self::TYPE_LABELS, 'Not Specified');
    }

    public function getResponsibilityLabelAttribute(): string
    {
        return $this->resolveLabel('responsibility', self::RESPONSIBILITY_LABELS, 'Not Specified');
    }

    public function getStatusLabelAttribute(): string
    {
        return $this->resolveLabel('status', self::STATUS_LABELS, 'Not Specified');
    }

    public function getApprehensionMethodLabelAttribute(): string
    {
        return $this->resolveLabel('apprehension_method', self::APPREHENSION_METHOD_LABELS, self::APPREHENSION_METHOD_LABELS[self::METHOD_ON_SITE]);
    }

    public function isNcap(): bool
    {
        return $this->apprehension_method === self::METHOD_NCAP;
    }

    public function getPaymentStatusLabelAttribute(): string
    {
        return $this->resolveLabel('payment_status', self::PAYMENT_STATUS_LABELS, 'Not Applicable');
    }

    /**
     * @param  array<string, string>  $labels
     */
    private function resolveLabel(string $attribute, array $labels, string $blankLabel): string
    {
        if (! array_key_exists($attribute, $this->attributes)) {
            return 'Not Available';
        }

        $value = $this->attributes[$attribute];
        $normalizedValue = Str::of($value ?? '')->trim()->toString();

        if ($normalizedValue === '') {
            return $blankLabel;
        }

        return $labels[$normalizedValue] ?? Str::headline($normalizedValue);
    }

    public function canTransitionTo(string $status): bool
    {
        if ($status === $this->status) {
            return true;
        }

        if ($status === 'settled' && ! in_array($this->payment_status, ['paid', 'waived'], true)) {
            return false;
        }

        return in_array($status, match ($this->status) {
            'reported' => ['under_review', 'contested', 'for_settlement', 'dismissed', 'closed'],
            'under_review' => ['reported', 'contested', 'for_settlement', 'dismissed', 'closed'],
            'contested' => ['under_review', 'for_settlement', 'dismissed', 'closed'],
            'for_settlement' => ['under_review', 'contested', 'settled', 'dismissed', 'closed'],
            'settled' => ['closed'], 'dismissed' => ['closed'],
            'closed' => [], default => [],
        }, true);
    }

    public function canBeArchived(): bool
    {
        return $this->archived_at === null
            && in_array($this->status, self::RESOLVED_STATUSES, true)
            && (in_array($this->payment_status, ['paid', 'waived'], true)
                || ($this->payment_status === 'not_applicable' && (float) $this->fine_amount === 0.0));
    }
}
