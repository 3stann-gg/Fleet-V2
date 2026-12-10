<?php

namespace App\Services;

use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Internal registration and insurance records for Fleet vehicles.
 *
 * The values here are entered by authorized Fleet staff from the vehicle's documents. A
 * "Valid" assessment means the internally recorded expiry date has not passed; it is not an
 * LTO verification or a legal certification. Date-based states always derive from the stored
 * dates through VehicleOperationalHealthService::expiryAdvisory(), using the same approved
 * 7/30/60-day compliance thresholds, so no calculated status is stored.
 */
class VehicleRegistrationService
{
    public const AUDIT_MODULE = 'Vehicle Management';

    public const STATE_LABELS = [
        'not_recorded' => 'Not Recorded',
        'pending_documentation' => 'Pending Documentation',
        'valid' => 'Valid',
        'expiring_soon' => 'Expiring Soon',
        'expired' => 'Expired',
    ];

    /** Identifiers written by staff: letters, digits, spaces, hyphens and slashes only. */
    private const IDENTIFIER_PATTERN = '/\A[A-Z0-9][A-Z0-9 \-\/]*\z/';

    private const REGISTRATION_FIELDS = [
        'conduction_sticker_number',
        'mv_file_number',
        'engine_number',
        'chassis_number',
        'registration_record_status',
        'registration_date',
        'registration_expiry',
        'certificate_of_registration_number',
        'official_receipt_number',
    ];

    private const INSURANCE_FIELDS = [
        'insurance_policy_number',
        'insurance_expiry',
    ];

    private const TRANSFER_FIELDS = [
        'ownership_transfer_status',
        'ownership_transfer_completed_at',
    ];

    public function __construct(
        private VehicleOperationalHealthService $health,
    ) {}

    /**
     * Trim, collapse whitespace and upper-case submitted identifiers so validation and
     * uniqueness compare the same representation. No format is invented beyond that.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalize(array $input): array
    {
        foreach (Vehicle::REGISTRATION_IDENTIFIER_FIELDS as $field) {
            if (! array_key_exists($field, $input) || ! is_string($input[$field])) {
                continue;
            }

            $value = mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', $input[$field])));
            $input[$field] = $value === '' ? null : $value;
        }

        return $input;
    }

    /**
     * Validation rules shared by vehicle creation and the fleet manager update.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array<int, mixed>>
     */
    public function rules(array $input, ?Vehicle $existing, string $powertrainType, bool $partial): array
    {
        $presence = $partial ? ['sometimes', 'nullable'] : ['nullable'];
        $today = CarbonImmutable::now((string) config('app.timezone'))->toDateString();
        $condition = array_key_exists('vehicle_condition', $input) ? $input['vehicle_condition'] : $existing?->vehicle_condition;
        $transferStatus = array_key_exists('ownership_transfer_status', $input) ? $input['ownership_transfer_status'] : $existing?->ownership_transfer_status;
        $registrationDate = array_key_exists('registration_date', $input) ? $input['registration_date'] : $existing?->registration_date?->toDateString();
        $acquisitionDate = array_key_exists('acquisition_date', $input) ? $input['acquisition_date'] : $existing?->acquisition_date?->toDateString();
        $recordStatus = array_key_exists('registration_record_status', $input) ? $input['registration_record_status'] : $existing?->registration_record_status;
        $identifier = fn (string $field, int $max = 50): array => [
            ...$presence,
            'string',
            'max:'.$max,
            'regex:'.self::IDENTIFIER_PATTERN,
            Rule::unique('vehicles', $field)->ignore($existing?->getKey()),
        ];

        return [
            'conduction_sticker_number' => $identifier('conduction_sticker_number'),
            'mv_file_number' => $identifier('mv_file_number'),
            'engine_number' => [Rule::prohibitedIf($powertrainType === 'electric' && filled($input['engine_number'] ?? null)), ...$identifier('engine_number')],
            'chassis_number' => $identifier('chassis_number'),
            'certificate_of_registration_number' => $identifier('certificate_of_registration_number'),
            'official_receipt_number' => $identifier('official_receipt_number'),
            'insurance_policy_number' => [...$presence, 'string', 'max:100', 'regex:'.self::IDENTIFIER_PATTERN],
            'registration_record_status' => [...$presence, Rule::in(array_keys(Vehicle::REGISTRATION_RECORD_STATUSES))],
            'registration_date' => [...$presence, 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'registration_expiry' => [
                ...$presence,
                'date',
                Rule::requiredIf(in_array($recordStatus, ['recorded', 'reviewed'], true) && array_key_exists('registration_record_status', $input)),
                ...($registrationDate ? ['after:'.$registrationDate] : []),
            ],
            'ownership_transfer_status' => [
                Rule::prohibitedIf($condition !== 'second_hand' && filled($input['ownership_transfer_status'] ?? null)),
                ...$presence,
                Rule::in(array_keys(Vehicle::OWNERSHIP_TRANSFER_STATUSES)),
            ],
            'ownership_transfer_completed_at' => [
                Rule::prohibitedIf($transferStatus !== 'completed' && filled($input['ownership_transfer_completed_at'] ?? null)),
                Rule::requiredIf($transferStatus === 'completed' && array_key_exists('ownership_transfer_status', $input)),
                ...$presence,
                'date_format:Y-m-d',
                'before_or_equal:'.$today,
                ...($acquisitionDate ? ['after_or_equal:'.$acquisitionDate] : []),
            ],
            'registration_change_reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'engine_number.prohibited' => 'An engine number does not apply to a battery-electric vehicle.',
            'ownership_transfer_status.prohibited' => 'Ownership transfer tracking applies to second-hand vehicles.',
            'ownership_transfer_completed_at.prohibited' => 'A transfer completion date can only be recorded when the transfer is completed.',
            'ownership_transfer_completed_at.required' => 'Record the date the ownership transfer was completed.',
            'ownership_transfer_completed_at.after_or_equal' => 'The ownership transfer cannot be completed before the acquisition date.',
            'registration_expiry.required' => 'A recorded or reviewed registration needs its expiry date.',
            'registration_expiry.after' => 'The registration expiry must be after the registration date.',
            'registration_date.before_or_equal' => 'The registration date cannot be in the future.',
            '*.regex' => 'Use letters, numbers, spaces, hyphens or slashes only.',
            '*.unique' => 'This identifier is already recorded for another vehicle.',
        ];
    }

    /**
     * Reject silent overwrites. Replacing or clearing a recorded value needs a reason. Moving a
     * registration or insurance expiry later is a renewal and needs no reason.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $validated
     */
    public function assertChangesAllowed(array $before, array $validated): void
    {
        $reason = trim((string) ($validated['registration_change_reason'] ?? ''));
        $corrections = [];

        foreach ([...self::REGISTRATION_FIELDS, ...self::INSURANCE_FIELDS, ...self::TRANSFER_FIELDS] as $field) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }

            $old = $before[$field] ?? null;
            $new = $this->comparable($validated[$field]);

            if ($old === null || $old === $new) {
                continue;
            }

            if ($this->isRenewal($field, $old, $new)) {
                continue;
            }

            if ($field === 'registration_record_status' || ($field === 'ownership_transfer_status' && $old !== 'completed')) {
                continue;
            }

            $corrections[] = $field;
        }

        if ($corrections !== [] && mb_strlen($reason) < 5) {
            throw ValidationException::withMessages([
                'registration_change_reason' => 'Provide a reason (at least 5 characters) for correcting or clearing recorded registration, insurance or transfer information.',
            ]);
        }
    }

    /**
     * Stamp internal review metadata when a record is marked as internally reviewed.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function applyReview(array $before, array $validated, User $user): array
    {
        if (! array_key_exists('registration_record_status', $validated)) {
            return $validated;
        }

        if ($validated['registration_record_status'] === 'reviewed') {
            $changed = collect(self::REGISTRATION_FIELDS)
                ->contains(fn (string $field): bool => array_key_exists($field, $validated) && ($before[$field] ?? null) !== $this->comparable($validated[$field]));

            if ($changed || ($before['registration_reviewed_by'] ?? null) === null) {
                $validated['registration_reviewed_at'] = now();
                $validated['registration_reviewed_by'] = $user->getKey();
            }
        } else {
            $validated['registration_reviewed_at'] = null;
            $validated['registration_reviewed_by'] = null;
        }

        return $validated;
    }

    /**
     * Snapshot of the registration-related values used for change detection and auditing.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Vehicle $vehicle): array
    {
        $values = [];

        foreach ([...self::REGISTRATION_FIELDS, ...self::INSURANCE_FIELDS, ...self::TRANSFER_FIELDS, 'registration_reviewed_by'] as $field) {
            $values[$field] = $this->comparable($vehicle->getAttribute($field));
        }

        return $values;
    }

    /**
     * Audit registration, insurance and transfer changes separately. Identifiers are masked to
     * their last four characters so audit logs do not duplicate complete document numbers.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function audit(Vehicle $vehicle, array $before, array $after, ?string $reason, bool $created = false): void
    {
        $groups = [
            'Registration' => self::REGISTRATION_FIELDS,
            'Insurance' => self::INSURANCE_FIELDS,
            'Ownership Transfer' => self::TRANSFER_FIELDS,
        ];

        foreach ($groups as $name => $fields) {
            $changed = array_values(array_filter($fields, fn (string $field): bool => ($before[$field] ?? null) !== ($after[$field] ?? null)));

            if ($changed === []) {
                continue;
            }

            $expiryField = $name === 'Registration' ? 'registration_expiry' : ($name === 'Insurance' ? 'insurance_expiry' : null);
            $renewed = ! $created && $expiryField !== null
                && in_array($expiryField, $changed, true)
                && $this->isRenewal($expiryField, $before[$expiryField] ?? null, $after[$expiryField] ?? null);

            $action = match (true) {
                $created => "{$name} Record Created",
                $renewed => "{$name} Renewed",
                default => "{$name} Record Updated",
            };

            $reasonText = trim((string) $reason);

            AuditLogService::log(
                module: self::AUDIT_MODULE,
                action: $action,
                description: "{$action} for vehicle #{$vehicle->id}.".($reasonText !== '' ? " Reason: {$reasonText}" : ''),
                record: $vehicle,
                oldValues: $created ? null : $this->auditValues($before, $changed),
                newValues: $this->auditValues($after, $changed),
            );
        }
    }

    /**
     * Shared compliance assessment for registration, insurance, ownership transfer and
     * identifier completeness.
     *
     * @return array{
     *     registration: array{state: string, label: string, record_status: ?string, record_status_label: string, expiry: ?string, days_remaining: ?int, window: ?string, reviewed_at: ?string},
     *     insurance: array{state: string, label: string, expiry: ?string, days_remaining: ?int, window: ?string, reference_recorded: bool},
     *     ownership_transfer: array{applicable: bool, state: string, label: string, completed_at: ?string},
     *     identification: array{plate_recorded: bool, temporary_identifier_recorded: bool, label: string},
     *     information_gaps: list<string>,
     *     basis: string
     * }
     */
    public function assess(Vehicle $vehicle): array
    {
        $registrationAdvisory = $this->health->expiryAdvisory($vehicle->registration_expiry);
        $insuranceAdvisory = $this->health->expiryAdvisory($vehicle->insurance_expiry);
        $recordStatus = $vehicle->registration_record_status;

        $registrationState = match (true) {
            $registrationAdvisory['state'] === 'expired' => 'expired',
            $recordStatus === 'pending' => 'pending_documentation',
            default => $this->dateState($registrationAdvisory['state']),
        };
        $insuranceState = $this->dateState($insuranceAdvisory['state']);

        $isSecondHand = $vehicle->vehicle_condition === 'second_hand';
        $transferState = match (true) {
            ! $isSecondHand => 'not_applicable',
            $vehicle->ownership_transfer_status === null => 'not_recorded',
            default => $vehicle->ownership_transfer_status,
        };

        $plateRecorded = filled($vehicle->plate_number);
        $temporaryRecorded = filled($vehicle->conduction_sticker_number);
        $gaps = [];

        if ($registrationState === 'not_recorded') {
            $gaps[] = 'Registration expiry is not recorded; registration validity is unconfirmed.';
        }

        if ($registrationState === 'pending_documentation') {
            $gaps[] = 'Registration documentation is pending.';
        }

        if ($insuranceState === 'not_recorded') {
            $gaps[] = 'Insurance expiry is not recorded.';
        }

        if (! $plateRecorded) {
            $gaps[] = $temporaryRecorded
                ? 'Permanent plate number is pending; only a temporary identifier is recorded. A temporary identifier is not proof of road authorization.'
                : 'No plate number or temporary identifier is recorded.';
        }

        foreach ([
            'mv_file_number' => 'MV file number',
            'certificate_of_registration_number' => 'Certificate of Registration reference',
            'official_receipt_number' => 'Official Receipt reference',
            'chassis_number' => 'Chassis / VIN',
        ] as $field => $label) {
            if (blank($vehicle->getAttribute($field))) {
                $gaps[] = "{$label} is not recorded.";
            }
        }

        if ($vehicle->powertrain_type !== 'electric' && blank($vehicle->engine_number)) {
            $gaps[] = 'Engine number is not recorded.';
        }

        if ($transferState === 'not_recorded') {
            $gaps[] = 'Ownership transfer status is not recorded for this second-hand vehicle.';
        } elseif (in_array($transferState, ['pending', 'in_progress'], true)) {
            $gaps[] = 'Ownership transfer is not yet completed (advisory; it does not restrict the vehicle).';
        }

        return [
            'registration' => [
                'state' => $registrationState,
                'label' => self::STATE_LABELS[$registrationState],
                'record_status' => $recordStatus,
                'record_status_label' => Vehicle::REGISTRATION_RECORD_STATUSES[$recordStatus] ?? 'Not recorded',
                'expiry' => $vehicle->registration_expiry?->toDateString(),
                'days_remaining' => $registrationAdvisory['days_remaining'],
                'window' => str_starts_with($registrationAdvisory['state'], 'expiring_') ? $registrationAdvisory['label'] : null,
                'reviewed_at' => $vehicle->registration_reviewed_at?->toIso8601String(),
            ],
            'insurance' => [
                'state' => $insuranceState,
                'label' => self::STATE_LABELS[$insuranceState],
                'expiry' => $vehicle->insurance_expiry?->toDateString(),
                'days_remaining' => $insuranceAdvisory['days_remaining'],
                'window' => str_starts_with($insuranceAdvisory['state'], 'expiring_') ? $insuranceAdvisory['label'] : null,
                'reference_recorded' => filled($vehicle->insurance_policy_number),
            ],
            'ownership_transfer' => [
                'applicable' => $isSecondHand,
                'state' => $transferState,
                'label' => match ($transferState) {
                    'not_applicable' => 'Not Applicable',
                    'not_recorded' => 'Not Recorded',
                    default => Vehicle::OWNERSHIP_TRANSFER_STATUSES[$transferState],
                },
                'completed_at' => $vehicle->ownership_transfer_completed_at?->toDateString(),
            ],
            'identification' => [
                'plate_recorded' => $plateRecorded,
                'temporary_identifier_recorded' => $temporaryRecorded,
                'label' => match (true) {
                    $plateRecorded => 'Permanent plate recorded',
                    $temporaryRecorded => 'Temporary identifier only',
                    default => 'No identifier recorded',
                },
            ],
            'information_gaps' => $gaps,
            'basis' => 'Assessed from internally recorded Fleet dates and references. Not verified with the LTO or the insurer.',
        ];
    }

    /**
     * Mirrors the existing vehicle update authorization: the VehiclePolicy permission plus the
     * full-record branch of VehicleController::update. Role assignments are not changed.
     */
    public function canManage(User $user): bool
    {
        return $user->hasPermission('vehicles.update') && $user->hasRole('fleet_manager', 'it_admin');
    }

    /**
     * Registration presentation for the vehicle details screen. Users who may maintain
     * registration records see complete identifiers; other viewers see only the last four characters.
     *
     * @return array<string, mixed>
     */
    public function present(Vehicle $vehicle, User $user): array
    {
        $canManage = $this->canManage($user);
        $identifiers = [];

        foreach (Vehicle::REGISTRATION_IDENTIFIER_FIELDS as $field) {
            $value = $vehicle->getAttribute($field);
            $identifiers[$field] = $canManage ? $value : $this->mask($value);
        }

        return [
            'assessment' => $this->assess($vehicle),
            'identifiers' => $identifiers,
            'identifiers_masked' => ! $canManage,
            'registration_date' => $vehicle->registration_date?->toDateString(),
            'registration_record_status' => $vehicle->registration_record_status,
            'ownership_transfer_status' => $vehicle->ownership_transfer_status,
            'ownership_transfer_completed_at' => $vehicle->ownership_transfer_completed_at?->toDateString(),
        ];
    }

    public function mask(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        return mb_strlen($value) <= 4 ? str_repeat('•', mb_strlen($value)) : '••••'.mb_substr($value, -4);
    }

    private function dateState(string $advisoryState): string
    {
        return match (true) {
            $advisoryState === 'not_recorded' => 'not_recorded',
            $advisoryState === 'expired' => 'expired',
            str_starts_with($advisoryState, 'expiring_') => 'expiring_soon',
            default => 'valid',
        };
    }

    private function isRenewal(string $field, mixed $old, mixed $new): bool
    {
        return in_array($field, ['registration_expiry', 'insurance_expiry'], true)
            && $old !== null && $new !== null
            && (string) $new > (string) $old;
    }

    private function comparable(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === '' || $value === null) {
            return null;
        }

        if (is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}/', $value) === 1) {
            return substr($value, 0, 10);
        }

        return is_int($value) ? $value : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function auditValues(array $values, array $fields): array
    {
        $result = [];

        foreach ($fields as $field) {
            $result[$field] = in_array($field, Vehicle::REGISTRATION_IDENTIFIER_FIELDS, true)
                ? $this->mask($values[$field] ?? null)
                : ($values[$field] ?? null);
        }

        return $result;
    }
}
