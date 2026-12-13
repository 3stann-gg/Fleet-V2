<?php

namespace App\Services;

use App\Models\Clinical1\DispatchReceipt;
use App\Models\Driver;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Models\VehicleCapability;
use App\Services\Clinical1\VehicleRequirements;
use App\Support\AssignmentEligibility;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

class ReservationAssignmentEligibilityService
{
    private const CONFLICTING_STATUSES = [
        'Pending',
        'Approved',
        'Scheduled',
    ];

    /** @var array{key: string, rows: Collection<int, Reservation>}|null */
    private ?array $preloadedTrips = null;

    public function __construct(
        private DriverLicenseCompatibilityService $licenseCompatibility,
        private ReservationSettings $settings,
    ) {}

    public function requestedAt(string $scheduleDate, string $scheduleTime): CarbonImmutable
    {
        return CarbonImmutable::parse(
            "{$scheduleDate} {$scheduleTime}",
            config('app.timezone'),
        );
    }

    /**
     * The planned interval a reservation occupies its vehicle and driver.
     *
     * Reservations store only a start, so the configured reservation duration is the
     * planned length. A recorded route travel estimate longer than that extends it.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public function plannedInterval(Reservation $reservation, ?int $defaultDurationHours = null): array
    {
        $start = $this->requestedAt(
            $reservation->schedule_date->toDateString(),
            (string) $reservation->schedule_time,
        );

        return [
            'start' => $start,
            'end' => $start->addMinutes($this->plannedMinutes(
                $reservation->routePlan?->estimated_time,
                $defaultDurationHours ?? $this->defaultDurationHours(),
            )),
        ];
    }

    public function validateAndLock(
        ?int $vehicleId,
        ?int $driverId,
        string $scheduleDate,
        string $scheduleTime,
        int $durationHours,
        ?int $exceptReservationId = null,
        array $requiredCapabilityIds = [],
    ): void {
        $this->validatePairPresence($vehicleId, $driverId);

        if ($vehicleId === null) {
            return;
        }

        $vehicle = Vehicle::query()
            ->with('capabilities')
            ->lockForUpdate()
            ->find($vehicleId);
        $driver = Driver::query()
            ->with(['licenseCodes', 'qualifications'])
            ->lockForUpdate()
            ->find($driverId);

        if ($vehicle === null) {
            throw new RuntimeException('Selected vehicle was not found.');
        }

        if ($driver === null) {
            throw new RuntimeException('Selected driver was not found.');
        }

        $requestedAt = $this->requestedAt($scheduleDate, $scheduleTime);
        $requiredCapabilities = VehicleCapability::query()
            ->whereKey($requiredCapabilityIds)
            ->get();
        $receipt = $exceptReservationId === null ? null : Reservation::find($exceptReservationId)?->clinical1Receipt();

        $assessment = $this->assess(
            $vehicle,
            $driver,
            $requestedAt,
            $requestedAt->addHours($durationHours),
            $requiredCapabilities,
            $receipt,
            $exceptReservationId,
            requireAssignedPair: true,
            lock: true,
            defaultDurationHours: $durationHours,
        );

        if (! $assessment->isEligible()) {
            throw new RuntimeException($assessment->firstFailureMessage());
        }
    }

    /**
     * Revalidate a pair against a reservation's current state before a dispatch decision.
     *
     * Run inside the caller's transaction after locking the reservation, vehicle and driver.
     */
    public function validateForDispatch(
        Reservation $reservation,
        Vehicle $vehicle,
        Driver $driver,
        bool $requireAssignedPair,
    ): void {
        $assessment = $this->assessForDispatch($reservation, $vehicle, $driver, $requireAssignedPair, lock: true);

        if (! $assessment->isEligible()) {
            throw new RuntimeException($assessment->firstFailureMessage());
        }
    }

    /**
     * Read-only mandatory eligibility for a pair against a reservation's planned interval.
     *
     * @param  Collection<int, Reservation>|null  $conflictCandidates  Preloaded from conflictCandidatesForReservation() when assessing many pairs.
     */
    public function assessForDispatch(
        Reservation $reservation,
        Vehicle $vehicle,
        Driver $driver,
        bool $requireAssignedPair,
        bool $lock = false,
        ?Collection $conflictCandidates = null,
        ?int $defaultDurationHours = null,
    ): AssignmentEligibility {
        $defaultDurationHours ??= $this->defaultDurationHours();
        $interval = $this->plannedInterval($reservation, $defaultDurationHours);
        $reservation->loadMissing('requiredCapabilities');

        return $this->assess(
            $vehicle,
            $driver,
            $interval['start'],
            $interval['end'],
            $reservation->requiredCapabilities,
            $reservation->clinical1Receipt(),
            $reservation->id,
            $requireAssignedPair,
            $lock,
            $defaultDurationHours,
            $conflictCandidates,
        );
    }

    /**
     * Open reservations of any vehicle or driver that could overlap the reservation's planned interval.
     *
     * @return Collection<int, Reservation>
     */
    public function conflictCandidatesForReservation(Reservation $reservation, ?int $defaultDurationHours = null): Collection
    {
        $defaultDurationHours ??= $this->defaultDurationHours();
        $interval = $this->plannedInterval($reservation, $defaultDurationHours);

        return $this->conflictCandidates(
            $interval['start'],
            $interval['end'],
            $defaultDurationHours,
            null,
            null,
            $reservation->id,
            false,
        );
    }

    /**
     * @return Collection<int, Vehicle>
     */
    public function eligibleVehicles(
        string $scheduleDate,
        string $scheduleTime,
        int $durationHours,
        ?Reservation $existingReservation = null,
        array $requiredCapabilityIds = [],
    ): Collection {
        $requestedAt = $this->requestedAt($scheduleDate, $scheduleTime);
        $requestedEnd = $requestedAt->addHours($durationHours);
        $existingVehicleId = $existingReservation?->vehicle_id;
        $receipt = $existingReservation?->clinical1Receipt();
        $requiredCapabilities = VehicleCapability::query()
            ->whereKey($requiredCapabilityIds)
            ->get();
        $conflictCandidates = $this->conflictCandidates(
            $requestedAt,
            $requestedEnd,
            $durationHours,
            null,
            null,
            $existingReservation?->id,
            false,
        );

        return $this->withPreloadedDriverTrips($requestedAt, $requestedEnd, $existingReservation?->id, fn (): Collection => Vehicle::query()
            ->with(['capabilities', 'drivers.licenseCodes', 'drivers.qualifications'])
            ->whereNull('archived_at')
            ->where(function ($query) use ($existingVehicleId) {
                $query->where('status', 'Available');

                if ($existingVehicleId !== null) {
                    $query->orWhere('id', $existingVehicleId);
                }
            })
            ->orderBy('brand')
            ->orderBy('model')
            ->get()
            ->map(function (Vehicle $vehicle) use (
                $requestedAt,
                $requestedEnd,
                $durationHours,
                $existingReservation,
                $requiredCapabilities,
                $receipt,
                $conflictCandidates,
            ): Vehicle {
                $eligibleDrivers = collect();
                $firstReason = null;

                foreach ($vehicle->drivers as $driver) {
                    $reason = $this->assess(
                        $vehicle,
                        $driver,
                        $requestedAt,
                        $requestedEnd,
                        $requiredCapabilities,
                        $receipt,
                        $existingReservation?->id,
                        requireAssignedPair: true,
                        lock: false,
                        defaultDurationHours: $durationHours,
                        conflictCandidates: $conflictCandidates,
                    )->firstFailureMessage();

                    $isExistingUnchangedPair = $existingReservation !== null
                        && (int) $existingReservation->vehicle_id === (int) $vehicle->id
                        && (int) $existingReservation->driver_id === (int) $driver->id
                        && $existingReservation->schedule_date?->toDateString() === $requestedAt->toDateString()
                        && substr((string) $existingReservation->schedule_time, 0, 5) === $requestedAt->format('H:i');

                    if ($reason === null || ($receipt === null && $isExistingUnchangedPair)) {
                        $driver->setAttribute('reservation_eligible', $reason === null);
                        $driver->setAttribute('reservation_eligibility_message', $reason);
                        $driver->setAttribute('reservation_existing_assignment', $isExistingUnchangedPair);
                        $eligibleDrivers->push($driver);
                    } elseif ($firstReason === null) {
                        $firstReason = $reason;
                    }
                }

                $vehicle->setRelation('drivers', $eligibleDrivers);
                $vehicle->setAttribute('reservation_eligibility_message', $firstReason);

                return $vehicle;
            }));
    }

    private function validatePairPresence(?int $vehicleId, ?int $driverId): void
    {
        if ($vehicleId !== null && $driverId === null) {
            throw new RuntimeException('A driver must be assigned when a vehicle is selected.');
        }

        if ($vehicleId === null && $driverId !== null) {
            throw new RuntimeException('A driver cannot be assigned without a vehicle.');
        }
    }

    /**
     * Evaluate every mandatory condition for a pair. Failures keep the established
     * precedence, so the first failure is the message users already receive.
     *
     * @param  Collection<int, VehicleCapability>  $requiredCapabilities
     * @param  Collection<int, Reservation>|null  $conflictCandidates
     */
    private function assess(
        Vehicle $vehicle,
        Driver $driver,
        CarbonImmutable $start,
        CarbonImmutable $end,
        Collection $requiredCapabilities,
        ?DispatchReceipt $receipt,
        ?int $exceptReservationId,
        bool $requireAssignedPair,
        bool $lock,
        int $defaultDurationHours,
        ?Collection $conflictCandidates = null,
    ): AssignmentEligibility {
        $failures = [];
        $advisories = [];
        $fail = function (string $code, string $message) use (&$failures): void {
            $failures[] = ['code' => $code, 'message' => $message];
        };

        if ($receipt !== null && ! VehicleRequirements::matches($receipt, $vehicle)) {
            $fail('clinical1_vehicle_requirements', 'The vehicle lacks verified Clinic 1 seating, readiness, or transport capabilities.');
        }

        if ($vehicle->archived_at !== null) {
            $fail('vehicle_archived', 'Selected vehicle is archived.');
        }

        if ($vehicle->status !== 'Available') {
            $fail('vehicle_unavailable', "Selected vehicle is {$vehicle->status}.");
        }

        if ($driver->archived_at !== null) {
            $fail('driver_archived', 'Selected driver is archived.');
        }

        if ($driver->status !== 'Available') {
            $fail('driver_unavailable', match ($driver->status) {
                'Inactive' => 'Selected driver is inactive.',
                'On Leave' => 'Selected driver is on leave.',
                default => "Selected driver is {$driver->status}.",
            });
        }

        if ($requireAssignedPair && (int) $driver->assigned_vehicle_id !== (int) $vehicle->id) {
            $fail('driver_not_assigned_to_vehicle', 'The selected driver is not assigned to the selected vehicle.');
        }

        $capability = $vehicle->capabilityAdvisory($requiredCapabilities);

        if ($capability['state'] === 'warning') {
            $fail('vehicle_capability_missing', $capability['message']);
        }

        $qualification = $driver->qualificationAdvisory($vehicle->vehicle_type);

        if (($qualification['is_qualified'] ?? null) !== true) {
            $fail('driver_not_qualified', 'Driver is not qualified to operate the selected vehicle type.');
        }

        // A delayed departure shifts the trip later, so the license must cover the shifted end too.
        $effectiveStart = $start->max(CarbonImmutable::now());
        $coverageEnd = $effectiveStart->addSeconds((int) $start->diffInSeconds($end, true));
        $compatibility = $this->licenseCompatibility->evaluate(
            $driver,
            $vehicle,
            $start,
            $coverageEnd,
        );

        foreach ([
            'license_expiry_status' => 'license_expiry',
            'dl_code_status' => 'license_dl_code',
            'transmission_status' => 'license_transmission',
            'license_classification_status' => 'license_classification',
        ] as $checkName => $code) {
            $check = $compatibility[$checkName];

            if ($check['impact'] === 'blocking' || ($check['essential_gap'] ?? false)) {
                $fail($code, match ($checkName) {
                    'license_expiry_status' => $check['message'],
                    'dl_code_status' => 'Driver is not licensed for the selected vehicle category.',
                    'transmission_status' => 'Driver does not have the required transmission authorization.',
                    'license_classification_status' => $check['message'],
                });
            }
        }

        foreach ($compatibility['warnings'] ?? [] as $warning) {
            $advisories[] = ['code' => 'license_advisory', 'message' => $warning];
        }

        $medical = $this->medicalCertificateFailure($driver, $coverageEnd);

        if ($medical !== null) {
            $fail('driver_medical_certificate', $medical);
        }

        $experience = $this->experienceFailure($driver, $vehicle, $start);

        if ($experience !== null) {
            $fail('driver_experience', $experience);
        }

        // Locked checks stop early so conflict and workload rows are locked only for an otherwise eligible pair.
        if ($failures === [] || ! $lock) {
            $conflict = $this->scheduleConflict(
                $vehicle,
                $driver,
                $start,
                $end,
                $exceptReservationId,
                $lock,
                $defaultDurationHours,
                $conflictCandidates,
            );

            if ($conflict !== null) {
                $fail($conflict['code'], $conflict['message']);
            }
        }

        if ($failures === [] || ! $lock) {
            $workload = $this->workloadFailure($driver, $start, $end, $exceptReservationId, $lock, $defaultDurationHours);

            if ($workload !== null) {
                $fail('driver_workload', $workload);
            }
        }

        return new AssignmentEligibility($failures, $advisories);
    }

    /**
     * The medical certificate must be recorded and valid through the day the trip ends.
     */
    private function medicalCertificateFailure(Driver $driver, CarbonImmutable $coverageEnd): ?string
    {
        $expiry = $driver->medical_certificate_expiry;

        if ($expiry === null) {
            return 'Driver has no recorded medical certificate.';
        }

        $expiryDate = $expiry->toDateString();

        if ($expiryDate < CarbonImmutable::now()->toDateString()) {
            return "Driver's medical certificate expired on {$expiryDate}.";
        }

        if ($expiryDate < $coverageEnd->toDateString()) {
            return "Driver's medical certificate expires on {$expiryDate}, before the trip ends.";
        }

        return null;
    }

    /**
     * Minimum whole years of driving experience for the vehicle type, counted at the trip start.
     */
    private function experienceFailure(Driver $driver, Vehicle $vehicle, CarbonImmutable $start): ?string
    {
        $type = (string) $vehicle->vehicle_type;
        $minimum = (int) (config("fleet_driver_criteria.minimum_experience_years.by_vehicle_type.{$type}")
            ?? config('fleet_driver_criteria.minimum_experience_years.default', 0));

        if ($minimum <= 0) {
            return null;
        }

        $years = $driver->experienceYearsAt($start);
        $requirement = ($type !== '' ? "{$type} assignments require" : 'This assignment requires')
            ." at least {$minimum} ".Str::plural('year', $minimum).' of driving experience.';

        if ($years === null) {
            return "Driver's driving start date is not recorded. {$requirement}";
        }

        if ($years < $minimum) {
            return "Driver has {$years} ".Str::plural('year', $years)." of driving experience. {$requirement}";
        }

        return null;
    }

    /**
     * Trips less than the minimum rest apart form one duty period, whose total trip time may not
     * exceed the maximum. Open trips use their planned interval, extended while a started trip
     * is still running; completed trips count with their actual start and completion times.
     */
    private function workloadFailure(
        Driver $driver,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?int $exceptReservationId,
        bool $lock,
        int $defaultDurationHours,
    ): ?string {
        $maxMinutes = max(1, (int) config('fleet_driver_criteria.workload.max_duty_hours', 10)) * 60;
        $restMinutes = max(0, (int) config('fleet_driver_criteria.workload.min_rest_hours', 8)) * 60;
        $intervals = $this->driverTripIntervals($driver, $start, $end, $exceptReservationId, $lock, $defaultDurationHours);
        $intervals[] = ['start' => $start, 'end' => $end, 'requested' => true];
        usort($intervals, fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $period = null;
        $current = null;

        foreach ($intervals as $interval) {
            if ($current === null || $interval['start']->gte($current['end']->addMinutes($restMinutes))) {
                if ($current !== null && $current['requested']) {
                    $period = $current;
                }
                $current = ['end' => $interval['end'], 'minutes' => 0, 'covered_until' => null, 'requested' => false];
            }

            // Count overlapping time once, so the total is the time actually spent on trips.
            $countFrom = $current['covered_until'] === null ? $interval['start'] : $interval['start']->max($current['covered_until']);

            if ($interval['end']->gt($countFrom)) {
                $current['minutes'] += (int) $countFrom->diffInMinutes($interval['end'], true);
                $current['covered_until'] = $interval['end'];
            }

            $current['end'] = $current['end']->max($interval['end']);
            $current['requested'] = $current['requested'] || ($interval['requested'] ?? false);
        }

        if ($current !== null && $current['requested']) {
            $period = $current;
        }

        if ($period === null || $period['minutes'] <= $maxMinutes) {
            return null;
        }

        $maxHours = intdiv($maxMinutes, 60);
        $restHours = intdiv($restMinutes, 60);
        $hours = rtrim(rtrim(number_format($period['minutes'] / 60, 1), '0'), '.');

        return "Driver would exceed {$maxHours} hours of trips without an {$restHours}-hour rest ({$hours} hours in this duty period).";
    }

    /**
     * Trip intervals of the driver's open and completed reservations near the requested trip.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable}>
     */
    private function driverTripIntervals(
        Driver $driver,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?int $exceptReservationId,
        bool $lock,
        int $defaultDurationHours,
    ): array {
        $preloaded = $this->preloadedTrips;

        if (! $lock && $preloaded !== null && $preloaded['key'] === $this->tripWindowKey($start, $end, $exceptReservationId)) {
            $reservations = $preloaded['rows']->where('driver_id', $driver->id);
        } else {
            $query = $this->driverTripQuery($start, $end, $exceptReservationId)->where('driver_id', $driver->id);

            if ($lock) {
                $query->lockForUpdate();
            }

            $reservations = $query->get();
        }

        $now = CarbonImmutable::now();

        return $reservations->map(function (Reservation $reservation) use ($defaultDurationHours, $now): array {
            $planned = $this->plannedInterval($reservation, $defaultDurationHours);
            $startedAt = $reservation->dispatch?->started_at;
            $completedAt = $reservation->dispatch?->completed_at;

            if ($startedAt === null) {
                return ['start' => $planned['start'], 'end' => $planned['end']];
            }

            $startedAt = CarbonImmutable::instance($startedAt);

            if ($completedAt !== null) {
                return ['start' => $startedAt, 'end' => CarbonImmutable::instance($completedAt)->max($startedAt)];
            }

            $length = (int) $planned['start']->diffInSeconds($planned['end'], true);

            return ['start' => $startedAt, 'end' => $planned['end']->max($startedAt->addSeconds($length))->max($now)];
        })->values()->all();
    }

    /**
     * Open and completed reservations near a requested trip, for the workload check.
     *
     * A duty period holds at most max_duty_hours of trips joined by gaps shorter than the rest,
     * so four days on either side covers every trip that could join the requested one.
     *
     * @return Builder<Reservation>
     */
    private function driverTripQuery(CarbonImmutable $start, CarbonImmutable $end, ?int $exceptReservationId): Builder
    {
        $query = Reservation::query()
            ->with(['routePlan:id,reservation_id,estimated_time', 'dispatch:id,reservation_id,started_at,completed_at'])
            ->whereNotNull('driver_id')
            ->whereNull('archived_at')
            ->whereIn('status', [...self::CONFLICTING_STATUSES, 'Completed'])
            ->whereBetween('schedule_date', [$start->subDays(4)->toDateString(), $end->addDays(4)->toDateString()])
            ->orderBy('id');

        if ($exceptReservationId !== null) {
            $query->where('id', '!=', $exceptReservationId);
        }

        return $query;
    }

    /**
     * Run a read-only assessment of many pairs for one requested trip with every driver's nearby
     * trips loaded once. The preload applies only to unlocked checks of that exact trip window
     * and is discarded when the callback returns, so it never outlives the comparison.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withPreloadedDriverTrips(CarbonImmutable $start, CarbonImmutable $end, ?int $exceptReservationId, Closure $callback): mixed
    {
        $previous = $this->preloadedTrips;
        $this->preloadedTrips = [
            'key' => $this->tripWindowKey($start, $end, $exceptReservationId),
            'rows' => $this->driverTripQuery($start, $end, $exceptReservationId)->get(),
        ];

        try {
            return $callback();
        } finally {
            $this->preloadedTrips = $previous;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withPreloadedDriverTripsForReservation(Reservation $reservation, ?int $defaultDurationHours, Closure $callback): mixed
    {
        $interval = $this->plannedInterval($reservation, $defaultDurationHours ?? $this->defaultDurationHours());

        return $this->withPreloadedDriverTrips($interval['start'], $interval['end'], $reservation->id, $callback);
    }

    private function tripWindowKey(CarbonImmutable $start, CarbonImmutable $end, ?int $exceptReservationId): string
    {
        return $start->toIso8601String().'|'.$end->toIso8601String().'|'.($exceptReservationId ?? '-');
    }

    /**
     * Half-open overlap check, so back-to-back reservations remain allowed.
     *
     * @param  Collection<int, Reservation>|null  $candidates
     * @return array{code: string, message: string}|null
     */
    private function scheduleConflict(
        Vehicle $vehicle,
        Driver $driver,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?int $exceptReservationId,
        bool $lock,
        int $defaultDurationHours,
        ?Collection $candidates,
    ): ?array {
        $candidates ??= $this->conflictCandidates(
            $start,
            $end,
            $defaultDurationHours,
            [$vehicle->id],
            [$driver->id],
            $exceptReservationId,
            $lock,
        );

        foreach ($candidates as $reservation) {
            if ($exceptReservationId !== null && (int) $reservation->id === $exceptReservationId) {
                continue;
            }

            $sharesDriver = (int) $reservation->driver_id === (int) $driver->id;
            $sharesVehicle = (int) $reservation->vehicle_id === (int) $vehicle->id;

            if (! $sharesDriver && ! $sharesVehicle) {
                continue;
            }

            $existing = $this->plannedInterval($reservation, $defaultDurationHours);

            if (! ($existing['start']->lt($end) && $start->lt($existing['end']))) {
                continue;
            }

            return $sharesDriver
                ? ['code' => 'driver_schedule_conflict', 'message' => 'Driver already has a conflicting assignment during the requested schedule.']
                : ['code' => 'vehicle_schedule_conflict', 'message' => 'Vehicle already has a conflicting reservation during the requested schedule.'];
        }

        return null;
    }

    /**
     * Open reservations whose planned interval can reach [start, end).
     *
     * The window is derived from each reservation's own planned length: a reservation
     * without a longer route estimate cannot start earlier than start minus the
     * configured duration, while open reservations with a longer route estimate are
     * always considered. Terminal statuses are excluded, so history is never loaded.
     *
     * @param  list<int>|null  $vehicleIds
     * @param  list<int>|null  $driverIds
     * @return Collection<int, Reservation>
     */
    private function conflictCandidates(
        CarbonImmutable $start,
        CarbonImmutable $end,
        int $defaultDurationHours,
        ?array $vehicleIds,
        ?array $driverIds,
        ?int $exceptReservationId,
        bool $lock,
    ): Collection {
        $defaultMinutes = $this->plannedMinutes(null, $defaultDurationHours);
        $query = Reservation::query()
            ->with('routePlan:id,reservation_id,estimated_time')
            ->whereNull('archived_at')
            ->whereIn('status', self::CONFLICTING_STATUSES)
            ->where('schedule_date', '<', $end->addDay()->toDateString())
            ->where(function ($query) use ($start, $defaultMinutes) {
                $query->where('schedule_date', '>=', $start->subMinutes($defaultMinutes)->toDateString())
                    ->orWhereHas('routePlan', function ($routePlan) use ($defaultMinutes) {
                        $routePlan->where('estimated_time', '>', $defaultMinutes);
                    });
            })
            ->orderBy('schedule_date')
            ->orderBy('schedule_time')
            ->orderBy('id');

        if ($vehicleIds !== null || $driverIds !== null) {
            $query->where(function ($query) use ($vehicleIds, $driverIds) {
                $query->whereIn('vehicle_id', $vehicleIds ?? [])
                    ->orWhereIn('driver_id', $driverIds ?? []);
            });
        } else {
            $query->where(function ($query) {
                $query->whereNotNull('vehicle_id')->orWhereNotNull('driver_id');
            });
        }

        if ($exceptReservationId !== null) {
            $query->where('id', '!=', $exceptReservationId);
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function plannedMinutes(?int $routeEstimateMinutes, int $defaultDurationHours): int
    {
        return max($defaultDurationHours * 60, (int) $routeEstimateMinutes);
    }

    public function defaultDurationHours(): int
    {
        return $this->settings->current()['defaultDurationHours'];
    }
}
