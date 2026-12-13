<?php

/*
|--------------------------------------------------------------------------
| NCAP notice handling (panel correction #8)
|--------------------------------------------------------------------------
|
| default_contest_days: used only when staff do not enter the contest deadline printed on the
| notice. Periods differ between issuing agencies, so the notice always wins. The default is an
| internal planning value, not a legal rule.
|
| reminder_days: in-app reminders to users who review violations, this many days before the
| contest deadline, on the deadline itself, and once after it passes.
|
*/

return [
    'default_contest_days' => max(1, min(60, (int) env('FLEET_NCAP_DEFAULT_CONTEST_DAYS', 7))),

    'reminder_days' => max(1, min(30, (int) env('FLEET_NCAP_REMINDER_DAYS', 3))),
];
