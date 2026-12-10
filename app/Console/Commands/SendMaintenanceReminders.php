<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FleetNotificationCheckService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

/**
 * Creates in-app maintenance reminders without anyone opening the notifications page.
 *
 * Recipients are active users whose role can view the Maintenance module. The command reuses
 * FleetNotificationCheckService, so date-based work-order reminders keep their existing
 * maintenance_due event keys and plan reminders use maintenance_plan_due keys; repeated runs
 * update the same notification instead of creating duplicates. Only database notifications
 * are created: no email or SMS is sent.
 */
#[Signature('fleet:maintenance-reminders')]
#[Description('Create in-app upcoming, due and overdue preventive maintenance reminders for authorized users')]
class SendMaintenanceReminders extends Command implements Isolatable
{
    public function handle(FleetNotificationCheckService $checker): int
    {
        $recipients = 0;

        User::query()
            ->orderBy('id')
            ->each(function (User $user) use ($checker, &$recipients): void {
                if ($user->status === 'inactive' || $user->isRetiredFinanceAccount() || ! $user->canViewModule('maintenance')) {
                    return;
                }

                $checker->checkMaintenance($user);
                $recipients++;
            });

        $this->line(json_encode(['result' => 'complete', 'recipients' => $recipients], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
