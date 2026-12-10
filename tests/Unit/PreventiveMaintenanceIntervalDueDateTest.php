<?php

use App\Services\PreventiveMaintenanceRecurrenceCalculator;
use Carbon\CarbonImmutable;

function p3uDate(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, 'Asia/Manila');
}

function p3uDue(string $anchor, string $unit, int $value, bool $preserveMonthEnd = false): string
{
    return (new PreventiveMaintenanceRecurrenceCalculator)
        ->calculateIntervalDueDate(p3uDate($anchor), $unit, $value, $preserveMonthEnd)
        ->toDateString();
}

it('calculates weekly plan intervals from the anchor date', function (string $anchor, int $weeks, string $expected) {
    expect(p3uDue($anchor, 'weeks', $weeks))->toBe($expected);
})->with([
    'one week' => ['2026-10-01', 1, '2026-10-08'],
    'two weeks across a month' => ['2026-10-25', 2, '2026-11-08'],
    'across a year end' => ['2026-12-28', 1, '2027-01-04'],
    'across a leap day' => ['2028-02-25', 1, '2028-03-03'],
]);

it('calculates monthly plan intervals without month overflow', function (string $anchor, int $months, bool $preserve, string $expected) {
    expect(p3uDue($anchor, 'months', $months, $preserve))->toBe($expected);
})->with([
    'one month' => ['2026-10-15', 1, false, '2026-11-15'],
    'january 31 to february 28' => ['2027-01-31', 1, false, '2027-02-28'],
    'january 31 to leap february 29' => ['2028-01-31', 1, false, '2028-02-29'],
    'leap february 29 plus twelve months' => ['2028-02-29', 12, false, '2029-02-28'],
    'six months from august 31' => ['2026-08-31', 6, false, '2027-02-28'],
    'month-end preserved' => ['2026-04-30', 1, true, '2026-05-31'],
    'month-end preserved over three months' => ['2026-11-30', 3, true, '2027-02-28'],
]);

it('matches the existing single-interval recurrence calculation', function (string $anchor, string $frequency, bool $preserve) {
    $calculator = new PreventiveMaintenanceRecurrenceCalculator;

    expect($calculator->calculateIntervalDueDate(p3uDate($anchor), $frequency === 'weekly' ? 'weeks' : 'months', 1, $preserve)->toDateString())
        ->toBe($calculator->calculateNextDueDate(p3uDate($anchor), $frequency, 1, $preserve)->toDateString());
})->with([
    ['2026-10-01', 'weekly', false],
    ['2027-01-31', 'monthly', false],
    ['2028-01-31', 'monthly', false],
    ['2026-04-30', 'monthly', true],
]);

it('rejects invalid plan intervals', function (string $unit, int $value, bool $preserve) {
    (new PreventiveMaintenanceRecurrenceCalculator)->calculateIntervalDueDate(p3uDate('2026-10-01'), $unit, $value, $preserve);
})->with([
    'zero' => ['months', 0, false],
    'negative' => ['weeks', -1, false],
    'unsupported unit' => ['days', 30, false],
    'month-end with weeks' => ['weeks', 2, true],
])->throws(InvalidArgumentException::class);
