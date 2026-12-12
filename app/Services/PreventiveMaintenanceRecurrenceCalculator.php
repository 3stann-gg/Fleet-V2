<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class PreventiveMaintenanceRecurrenceCalculator
{
    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public function calculateNextDueDate(
        CarbonImmutable $completionDate,
        string $frequency,
        int $interval = 1,
        bool $preserveMonthEnd = false,
    ): CarbonImmutable {
        if ($interval !== 1) {
            throw new InvalidArgumentException(
                'The preventive maintenance recurrence interval must be exactly 1.'
            );
        }

        if (! in_array($frequency, [self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY], true)) {
            throw new InvalidArgumentException(
                'The preventive maintenance recurrence frequency must be weekly or monthly.'
            );
        }

        if ($frequency === self::FREQUENCY_WEEKLY && $preserveMonthEnd) {
            throw new InvalidArgumentException(
                'Month-end preservation is only supported for monthly recurrence.'
            );
        }

        $normalizedCompletionDate = $completionDate->startOfDay();

        if ($frequency === self::FREQUENCY_WEEKLY) {
            return $normalizedCompletionDate
                ->addWeek()
                ->startOfDay();
        }

        $nextDueDate = $normalizedCompletionDate->addMonthNoOverflow();

        if ($preserveMonthEnd) {
            $nextDueDate = $nextDueDate->endOfMonth();
        }

        return $nextDueDate->startOfDay();
    }

    /**
     * Next calendar threshold for a configured plan interval. Uses the same boundary rules as
     * calculateNextDueDate(): dates are normalized to the start of the day, months never
     * overflow (31 January + 1 month = 28 or 29 February), and month-end preservation is
     * available only for monthly intervals. calculateNextDueDate() is unchanged.
     */
    public function calculateIntervalDueDate(
        CarbonImmutable $anchorDate,
        string $unit,
        int $value,
        bool $preserveMonthEnd = false,
    ): CarbonImmutable {
        if ($value < 1) {
            throw new InvalidArgumentException('The maintenance time interval must be at least 1.');
        }

        if (! in_array($unit, ['weeks', 'months'], true)) {
            throw new InvalidArgumentException('The maintenance time interval unit must be weeks or months.');
        }

        if ($unit === 'weeks' && $preserveMonthEnd) {
            throw new InvalidArgumentException('Month-end preservation is only supported for monthly intervals.');
        }

        $normalizedAnchor = $anchorDate->startOfDay();

        if ($unit === 'weeks') {
            return $normalizedAnchor->addWeeks($value)->startOfDay();
        }

        $nextDueDate = $normalizedAnchor->addMonthsNoOverflow($value);

        if ($preserveMonthEnd) {
            $nextDueDate = $nextDueDate->endOfMonth();
        }

        return $nextDueDate->startOfDay();
    }
}
