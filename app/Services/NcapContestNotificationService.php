<?php

namespace App\Services;

use App\Models\TrafficViolation;
use App\Models\User;

/**
 * In-app reminders for NCAP contest deadlines (panel correction #8).
 *
 * Users who review traffic violations are reminded while an NCAP notice is still open for contest
 * (reported or under review): from the configured number of days before the deadline, on the
 * deadline itself, and once after it passes. The event key holds the violation, the recorded
 * deadline and the stage, so repeated or concurrent runs reuse one notification per stage, and a
 * corrected deadline starts a new cycle. Only database notifications are created.
 */
class NcapContestNotificationService
{
    public const EVENT_PREFIX = 'ncap_contest';

    public const SETTING_KEY = 'ncapContestDeadline';

    public function __construct(private NcapNoticeService $notices) {}

    public function canReceive(User $user): bool
    {
        return $user->hasPermission('traffic_violations.review') && $user->canViewModule('traffic_violations');
    }

    public function notify(User $user): void
    {
        if (! $this->canReceive($user)) {
            return;
        }

        $lastReminderDate = now()->addDays((int) config('fleet_ncap.reminder_days'))->toDateString();

        TrafficViolation::query()
            ->with('vehicle:id,plate_number')
            ->where('apprehension_method', TrafficViolation::METHOD_NCAP)
            ->whereNull('archived_at')
            ->whereNull('contest_filed_date')
            ->whereIn('status', NcapNoticeService::OPEN_FOR_CONTEST_STATUSES)
            ->whereNotNull('contest_deadline')
            ->whereDate('contest_deadline', '<=', $lastReminderDate)
            ->orderBy('id')
            ->each(function (TrafficViolation $violation) use ($user): void {
                $deadline = $this->notices->deadlineState($violation);

                if (! in_array($deadline['state'], ['due_soon', 'due_today', 'passed'], true)) {
                    return;
                }

                $date = $violation->contest_deadline->toDateString();
                $subject = "NCAP notice {$violation->notice_number}".($violation->vehicle?->plate_number ? " ({$violation->vehicle->plate_number})" : '');
                $stage = $deadline['state'] === 'due_soon' ? 'due_soon' : $deadline['state'];

                [$title, $message] = match ($stage) {
                    'passed' => ['NCAP Contest Period Ended', "{$subject}: the contest period ended on {$date}. Record the outcome or settlement."],
                    'due_today' => ['NCAP Contest Deadline Today', "{$subject}: today ({$date}) is the last day to contest."],
                    default => ['NCAP Contest Deadline Soon', "{$subject}: {$deadline['label']} (deadline {$date})."],
                };

                FleetNotificationService::createUniqueWhenEnabled(
                    self::SETTING_KEY,
                    $title,
                    $message,
                    self::EVENT_PREFIX.":{$violation->id}:{$date}:{$stage}",
                    true,
                    route('traffic-violations.index'),
                    $user,
                );
            });
    }
}
