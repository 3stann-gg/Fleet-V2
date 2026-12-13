<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FleetNotificationCheckService;
use App\Services\NcapContestNotificationService;
use App\Services\VehicleComplianceNotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

/**
 * Creates in-app maintenance and vehicle registration/insurance renewal reminders without
 * anyone opening the notifications page. One scheduled job covers both, so there is a single
 * isolation lock and no overlapping reminder jobs. The command name is kept from Phase 3.
 *
 * Maintenance reminders go to active users whose role can view the Maintenance module; renewal
 * reminders go to active users who can update vehicle records. The command reuses
 * FleetNotificationCheckService, so date-based work-order reminders keep their existing
 * maintenance_due event keys and plan reminders use maintenance_plan_due keys; repeated runs
 * update the same notification instead of creating duplicates. Only database notifications
 * are created: no email or SMS is sent.
 *
 * NCAP contest-deadline reminders (panel correction #8) go to active users who review traffic
 * violations, through the same job and lock.
 */
#[Signature('fleet:maintenance-reminders')]
#[Description('Create in-app preventive maintenance, vehicle registration/insurance renewal and NCAP contest-deadline reminders for authorized users')]
class SendMaintenanceReminders extends Command implements Isolatable
{
    public function handle(
        FleetNotificationCheckService $checker,
        VehicleComplianceNotificationService $complianceNotifications,
        NcapContestNotificationService $ncapNotifications,
    ): int {
        $recipients = 0;

        User::query()
            ->orderBy('id')
            ->each(function (User $user) use ($checker, $complianceNotifications, $ncapNotifications, &$recipients): void {
                if ($user->status === 'inactive' || $user->isRetiredFinanceAccount()) {
                    return;
                }

                $maintenance = $user->canViewModule('maintenance');
                $compliance = $complianceNotifications->canReceive($user);
                $ncap = $ncapNotifications->canReceive($user);

                if ($maintenance) {
                    $checker->checkMaintenance($user);
                }

                if ($compliance) {
                    $checker->checkVehicleCompliance($user);
                }

                if ($ncap) {
                    $checker->checkNcapContestDeadlines($user);
                }

                $recipients += ($maintenance || $compliance || $ncap) ? 1 : 0;
            });

        $this->line(json_encode(['result' => 'complete', 'recipients' => $recipients], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
