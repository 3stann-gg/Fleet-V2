<?php

namespace App\Services;

use App\Models\User;
use App\Models\Vehicle;

/**
 * In-app registration and insurance renewal reminders.
 *
 * Reminder stages reuse the approved compliance thresholds in config/fleet_health.php
 * (advisory 60, warning 30 and urgent 7 days, plus expired); they are internal reminder
 * windows, not legal deadlines. The event key contains the vehicle, the document, the
 * recorded expiry date and the stage, so repeated or concurrent runs reuse one notification
 * per user and stage, and a renewal (new expiry date) starts a fresh reminder cycle.
 * Vehicles without a recorded expiry never produce a reminder.
 */
class VehicleComplianceNotificationService
{
    public const EVENT_PREFIX = 'vehicle_compliance';

    public const SETTING_KEY = 'vehicleComplianceExpiring';

    public function __construct(
        private VehicleOperationalHealthService $health,
        private VehicleRegistrationService $registration,
    ) {}

    /**
     * Only users who can maintain vehicle records receive these reminders, so registration
     * details are not broadcast to roles that cannot act on them.
     */
    public function canReceive(User $user): bool
    {
        return $this->registration->canManage($user) && $user->canViewModule('vehicles');
    }

    public function notify(User $user): void
    {
        if (! $this->canReceive($user)) {
            return;
        }

        Vehicle::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query->whereNotNull('registration_expiry')->orWhereNotNull('insurance_expiry'))
            ->orderBy('id')
            ->each(function (Vehicle $vehicle) use ($user): void {
                $this->notifyDocument($user, $vehicle, 'registration', 'Registration');
                $this->notifyDocument($user, $vehicle, 'insurance', 'Insurance');
            });
    }

    private function notifyDocument(User $user, Vehicle $vehicle, string $document, string $label): void
    {
        $expiry = $vehicle->getAttribute("{$document}_expiry");
        $advisory = $this->health->expiryAdvisory($expiry);

        if ($expiry === null || ! ($advisory['state'] === 'expired' || str_starts_with($advisory['state'], 'expiring_'))) {
            return;
        }

        $date = $expiry->toDateString();
        $days = (int) $advisory['days_remaining'];
        $vehicleName = $vehicle->plate_number ?: trim("{$vehicle->brand} {$vehicle->model}") ?: "Vehicle #{$vehicle->id}";

        [$title, $message] = $advisory['state'] === 'expired'
            ? ["{$label} Expired", "{$vehicleName} {$document} expired on {$date} (recorded date). Record the renewal once completed."]
            : ["{$label} Expiring", "{$vehicleName} {$document} expires on {$date}, in {$days} day".($days === 1 ? '' : 's').' (recorded date).'];

        FleetNotificationService::createUniqueWhenEnabled(
            self::SETTING_KEY,
            $title,
            $message,
            self::EVENT_PREFIX.":{$document}:{$vehicle->id}:{$date}:{$advisory['state']}",
            true,
            route('fleet'),
            $user,
        );
    }
}
