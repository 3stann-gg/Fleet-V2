<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Services\Clinical1\ReservationMapping;
use RuntimeException;

class DispatchAssignmentService
{
    public function __construct(
        private DispatchSuitabilityService $suitabilityService,
        private ReservationAssignmentEligibilityService $eligibility,
        private ReservationSettings $settings,
    ) {}

    /** @return array{vehicle: Vehicle, driver: Driver} */
    public function validateManualPair(
        Reservation $reservation,
        int $vehicleId,
        int $driverId,
    ): array {
        ReservationMapping::assertOperationsEnabled($reservation);

        $vehicle = Vehicle::query()
            ->whereNull('archived_at')
            ->lockForUpdate()
            ->find($vehicleId);

        if (! $vehicle) {
            throw new RuntimeException('The selected vehicle is not available for dispatch.');
        }

        $driver = Driver::query()
            ->whereNull('archived_at')
            ->with(['qualifications', 'licenseCodes'])
            ->lockForUpdate()
            ->find($driverId);

        if (! $driver) {
            throw new RuntimeException('The selected driver is not available for dispatch.');
        }

        if ($vehicle->status !== 'Available') {
            throw new RuntimeException('The selected vehicle is not available.');
        }

        if ($driver->status !== 'Available') {
            throw new RuntimeException('The selected driver is not available.');
        }

        $candidate = $this->suitabilityService->evaluate(
            $reservation,
            $vehicle,
            $driver,
        );

        if (! in_array($candidate['status'], ['suitable', 'suitable_with_advisory'], true)) {
            $reason = collect([
                ...($candidate['blocking_concerns'] ?? []),
                ...($candidate['information_gaps'] ?? []),
            ])->filter()->first();

            throw new RuntimeException(
                $reason ?: 'The selected vehicle and driver pair is not suitable for this dispatch.'
            );
        }

        if ($reservation->clinical1Receipt() !== null) {
            $this->eligibility->validateAndLock(
                $vehicleId, $driverId, $reservation->schedule_date->toDateString(), (string) $reservation->schedule_time,
                $this->settings->current()['defaultDurationHours'], $reservation->id,
                $reservation->requiredCapabilities->modelKeys(),
            );
        }

        // Mandatory reservation-time rules (license through the trip, qualification, schedule conflicts)
        // also hold for dispatch decisions. Dispatch keeps its existing freedom to pair any eligible driver.
        $this->eligibility->validateForDispatch($reservation, $vehicle, $driver, requireAssignedPair: false);

        return compact('vehicle', 'driver');
    }

    /**
     * Revalidate the reservation's current pair from fresh, locked records before a
     * dispatch lifecycle step (driver acceptance or trip start). Call after locking the reservation.
     */
    public function revalidateAssignedPair(Reservation $reservation): void
    {
        ReservationMapping::assertOperationsEnabled($reservation);

        if (! $reservation->vehicle_id || ! $reservation->driver_id) {
            throw new RuntimeException('A vehicle and driver must both be assigned before dispatch.');
        }

        $vehicle = Vehicle::query()->lockForUpdate()->find($reservation->vehicle_id);
        $driver = Driver::query()
            ->with(['qualifications', 'licenseCodes'])
            ->lockForUpdate()
            ->find($reservation->driver_id);

        if (! $vehicle) {
            throw new RuntimeException('The assigned vehicle was not found.');
        }

        if (! $driver) {
            throw new RuntimeException('The assigned driver was not found.');
        }

        $this->eligibility->validateForDispatch(
            $reservation,
            $vehicle,
            $driver,
            requireAssignedPair: $reservation->clinical1Receipt() !== null,
        );

        $this->assertVehicleDocumentsCurrent($reservation, $vehicle);
    }

    /**
     * Applies the dispatch-creation rule for expired registration and insurance again when an
     * existing dispatch is accepted or started, so a document that expired after the dispatch was
     * created cannot be used. An unrecorded expiry stays a non-blocking information gap.
     */
    private function assertVehicleDocumentsCurrent(Reservation $reservation, Vehicle $vehicle): void
    {
        $suitability = $this->suitabilityService->evaluate($reservation, $vehicle);

        foreach (['registration', 'insurance'] as $document) {
            if (($suitability[$document]['impact'] ?? null) === 'blocking') {
                throw new RuntimeException($suitability[$document]['message']);
            }
        }
    }
}
