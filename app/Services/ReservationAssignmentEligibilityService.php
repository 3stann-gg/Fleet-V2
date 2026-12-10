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
use Illuminate\Support\Collection;
use RuntimeException;

class ReservationAssignmentEligibilityService
{
    private const CONFLICTING_STATUSES = [
        'Pending',
        'Approved',
        'Scheduled',
    ];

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

        return Vehicle::query()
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
            });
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
        $compatibility = $this->licenseCompatibility->evaluate(
            $driver,
            $vehicle,
            $start,
            $effectiveStart->addSeconds((int) $start->diffInSeconds($end, true)),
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

        // Locked checks stop early so conflict rows are locked only for an otherwise eligible pair.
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

        return new AssignmentEligibility($failures, $advisories);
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
