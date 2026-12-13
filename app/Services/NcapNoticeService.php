<?php

namespace App\Services;

use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\TrafficViolation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * NCAP (No Contact Apprehension Policy) notice handling (panel correction #8).
 *
 * A camera-captured notice is addressed to the registered owner, the hospital, by plate number.
 * The fleet must (1) record the notice facts, (2) find out who was driving from its own trip
 * records, (3) check that the plate on the notice is really this vehicle and (4) contest before
 * the deadline printed on the notice. Responsibility is still decided by a human reviewer, and
 * nothing here is verified with MMDA, LTO or any LGU: there is no government integration.
 */
class NcapNoticeService
{
    public const DISCLAIMER = 'Recorded from the notice received by the hospital. Not verified with the issuing agency; there is no government system integration.';

    /** Statuses in which the hospital has not yet contested, settled or closed the notice. */
    public const OPEN_FOR_CONTEST_STATUSES = ['reported', 'under_review'];

    /**
     * Validation rules for the notice fields, shared by the store and update requests.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        $ncap = 'apprehension_method,'.TrafficViolation::METHOD_NCAP;

        return [
            'apprehension_method' => ['nullable', Rule::in(array_keys(TrafficViolation::APPREHENSION_METHOD_LABELS))],
            'notice_number' => ['nullable', "required_if:{$ncap}", 'string', 'max:100'],
            'notice_date' => ['nullable', "required_if:{$ncap}", 'date', 'after_or_equal:violation_date', 'before_or_equal:today'],
            'notice_received_date' => ['nullable', "required_if:{$ncap}", 'date', 'after_or_equal:notice_date', 'before_or_equal:today'],
            'notice_plate_number' => ['nullable', "required_if:{$ncap}", 'string', 'max:20'],
            'contest_deadline' => ['nullable', 'date', 'after_or_equal:notice_received_date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'notice_number' => 'NCAP notice number',
            'notice_date' => 'notice date',
            'notice_received_date' => 'date the notice was received',
            'notice_plate_number' => 'plate number on the notice',
            'contest_deadline' => 'contest deadline',
        ];
    }

    /**
     * Normalize the notice fields before saving. An on-site citation never keeps notice data;
     * an NCAP notice without a printed contest deadline gets the configured planning default.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function prepare(array $validated, ?TrafficViolation $existing = null): array
    {
        $method = $validated['apprehension_method']
            ?? $existing?->apprehension_method
            ?? TrafficViolation::METHOD_ON_SITE;
        $validated['apprehension_method'] = $method;

        if ($method !== TrafficViolation::METHOD_NCAP) {
            foreach (TrafficViolation::NCAP_FIELDS as $field) {
                $validated[$field] = null;
            }

            return $validated;
        }

        if (filled($validated['notice_plate_number'] ?? null)) {
            $validated['notice_plate_number'] = mb_strtoupper((string) preg_replace('/\s+/', ' ', trim((string) $validated['notice_plate_number'])));
        }

        if (array_key_exists('contest_deadline', $validated) && blank($validated['contest_deadline']) && filled($validated['notice_received_date'] ?? null)) {
            $validated['contest_deadline'] = CarbonImmutable::parse($validated['notice_received_date'])
                ->addDays((int) config('fleet_ncap.default_contest_days'))
                ->toDateString();
        }

        return $validated;
    }

    /**
     * Whether the plate printed on the notice is the linked vehicle's plate, ignoring spaces,
     * dashes and letter case. Null when either plate is missing.
     */
    public function plateMatches(TrafficViolation $violation): ?bool
    {
        $vehiclePlate = $violation->vehicle?->plate_number;

        if (blank($violation->notice_plate_number) || blank($vehiclePlate)) {
            return null;
        }

        return $this->normalizePlate($violation->notice_plate_number) === $this->normalizePlate($vehiclePlate);
    }

    /**
     * @return array{state: string, label: string, days_remaining: ?int}
     */
    public function deadlineState(TrafficViolation $violation): array
    {
        if ($violation->contest_filed_date !== null) {
            return ['state' => 'contested', 'label' => 'Contest filed on '.$violation->contest_filed_date->toDateString(), 'days_remaining' => null];
        }

        if (! in_array($violation->status, self::OPEN_FOR_CONTEST_STATUSES, true)) {
            return ['state' => 'closed', 'label' => 'No contest pending ('.$violation->status_label.')', 'days_remaining' => null];
        }

        if ($violation->contest_deadline === null) {
            return ['state' => 'unknown', 'label' => 'Contest deadline not recorded', 'days_remaining' => null];
        }

        $days = (int) CarbonImmutable::today()->diffInDays(CarbonImmutable::parse($violation->contest_deadline->toDateString()), false);

        return match (true) {
            $days < 0 => ['state' => 'passed', 'label' => 'Contest period ended on '.$violation->contest_deadline->toDateString(), 'days_remaining' => $days],
            $days === 0 => ['state' => 'due_today', 'label' => 'Last day to contest is today', 'days_remaining' => 0],
            $days <= (int) config('fleet_ncap.reminder_days') => ['state' => 'due_soon', 'label' => "{$days} day".($days === 1 ? '' : 's').' left to contest', 'days_remaining' => $days],
            default => ['state' => 'open', 'label' => "{$days} days left to contest", 'days_remaining' => $days],
        };
    }

    /**
     * Find the trip(s) that had this vehicle on the road at the capture time, and who was driving.
     * Recorded trip start/finish times are the evidence. Approved reassignments are replayed, so a
     * vehicle or driver replaced later on the same dispatch is attributed to the right person. When
     * no trip covers the capture time, same-day dispatches that have no recorded start time are
     * listed as weaker, date-only matches; a trip with recorded times never matches by date alone.
     *
     * @return array{state: string, message: string, candidates: list<array<string, mixed>>}
     */
    public function driverMatches(int $vehicleId, string $date, ?string $time): array
    {
        $timezone = (string) config('app.timezone');
        $day = CarbonImmutable::parse($date, $timezone)->startOfDay();
        [$from, $until] = filled($time)
            ? array_fill(0, 2, CarbonImmutable::parse($day->toDateString().' '.substr((string) $time, 0, 5), $timezone))
            : [$day, $day->endOfDay()];
        $relations = ['reservation:id,vehicle_id,driver_id', 'tripLog:id,dispatch_id', 'reassignments' => fn ($query) => $query
            ->where('status', 'Approved')->whereNotNull('reviewed_at')->orderBy('reviewed_at')];

        $timed = Dispatch::query()
            ->with($relations)
            ->whereNotNull('started_at')
            ->where('started_at', '<=', $until)
            ->where(fn ($query) => $query->whereNull('completed_at')->orWhere('completed_at', '>=', $from))
            ->orderBy('started_at')
            ->limit(50)
            ->get()
            ->map(fn (Dispatch $dispatch): ?array => $this->candidate($dispatch, $vehicleId, $from, 'trip_time'))
            ->filter()
            ->values();

        $candidates = $timed->isNotEmpty() ? $timed : Dispatch::query()
            ->with($relations)
            ->whereNull('started_at')
            ->whereDate('dispatch_date', $day->toDateString())
            ->where('trip_status', '!=', 'Cancelled')
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn (Dispatch $dispatch): ?array => $this->candidate($dispatch, $vehicleId, $day->endOfDay(), 'dispatch_date'))
            ->filter()
            ->values();

        $candidates = $this->withDriverNames($candidates);
        $basis = $timed->isNotEmpty() ? 'recorded trip times' : 'the dispatch date only (no recorded trip covers the capture time)';

        return [
            'state' => match ($candidates->count()) {
                0 => 'none',
                1 => 'single',
                default => 'multiple',
            },
            'message' => match ($candidates->count()) {
                0 => 'No dispatch record places this vehicle on the road at the capture time. Identify the driver manually and note the basis.',
                1 => "One trip matches, based on {$basis}. Confirm with the driver and the trip log before review.",
                default => "{$candidates->count()} trips match, based on {$basis}. Choose the correct one before review.",
            },
            'candidates' => $candidates->all(),
        ];
    }

    /**
     * Notice summary for the details view.
     *
     * @return array<string, mixed>|null
     */
    public function present(TrafficViolation $violation): ?array
    {
        if (! $violation->isNcap()) {
            return null;
        }

        $plateMatches = $this->plateMatches($violation);

        return [
            'deadline' => $this->deadlineState($violation),
            'plate_matches' => $plateMatches,
            'plate_message' => match ($plateMatches) {
                true => 'The plate on the notice matches the linked vehicle.',
                false => 'The plate on the notice does not match the linked vehicle ('.$violation->vehicle?->plate_number.'). Check for a misread plate; this can be a ground to contest.',
                null => 'Plate comparison not possible: the notice plate or the linked vehicle is missing.',
            },
            'driver_match' => $violation->vehicle_id === null ? null : $this->driverMatches(
                (int) $violation->vehicle_id,
                $violation->violation_date->toDateString(),
                $violation->violation_time,
            ),
            'disclaimer' => self::DISCLAIMER,
        ];
    }

    /**
     * Short summary of the driver match, kept in the audit log when a notice is saved.
     *
     * @return array<string, mixed>|null
     */
    public function auditSummary(TrafficViolation $violation): ?array
    {
        if (! $violation->isNcap() || $violation->vehicle_id === null) {
            return null;
        }

        $match = $this->driverMatches((int) $violation->vehicle_id, $violation->violation_date->toDateString(), $violation->violation_time);

        return [
            'driver_match_state' => $match['state'],
            'driver_match_dispatch_ids' => array_column($match['candidates'], 'dispatch_id'),
            'driver_match_driver_ids' => array_column($match['candidates'], 'driver_id'),
            'plate_matches' => $this->plateMatches($violation),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function candidate(Dispatch $dispatch, int $vehicleId, CarbonImmutable $moment, string $basis): ?array
    {
        if ($dispatch->reservation === null) {
            return null;
        }

        $vehicleAtCapture = $dispatch->reservation->vehicle_id;
        $driverAtCapture = $dispatch->reservation->driver_id;

        foreach ($dispatch->reassignments->sortByDesc('reviewed_at') as $reassignment) {
            if ($reassignment->reviewed_at->greaterThan($moment)) {
                $vehicleAtCapture = $reassignment->original_vehicle_id ?? $vehicleAtCapture;
                $driverAtCapture = $reassignment->original_driver_id ?? $driverAtCapture;
            }
        }

        if ((int) $vehicleAtCapture !== $vehicleId) {
            return null;
        }

        return [
            'dispatch_id' => $dispatch->id,
            'dispatch_number' => $dispatch->dispatch_number,
            'reservation_id' => $dispatch->reservation_id,
            'trip_log_id' => $dispatch->tripLog?->id,
            'driver_id' => $driverAtCapture === null ? null : (int) $driverAtCapture,
            'driver_name' => null,
            'started_at' => $dispatch->started_at?->toIso8601String(),
            'completed_at' => $dispatch->completed_at?->toIso8601String(),
            'basis' => $basis,
            'reassigned' => $dispatch->reassignments->isNotEmpty(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @return Collection<int, array<string, mixed>>
     */
    private function withDriverNames(Collection $candidates): Collection
    {
        $names = Driver::query()
            ->whereIn('id', $candidates->pluck('driver_id')->filter()->unique()->values())
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Driver $driver): array => [$driver->id => trim("{$driver->first_name} {$driver->last_name}")]);

        return $candidates->map(fn (array $candidate): array => [
            ...$candidate,
            'driver_name' => $names[$candidate['driver_id']] ?? null,
        ]);
    }

    private function normalizePlate(string $plate): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
    }
}
