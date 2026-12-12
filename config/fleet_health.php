<?php

return [
    'compliance' => [
        'urgent_days' => 7,
        'warning_days' => 30,
        'advisory_days' => 60,
    ],

    'battery_health' => [
        'good_minimum_percent' => 80,
        'monitor_minimum_percent' => 60,
    ],

    'maintenance' => [
        'due_soon_days' => 30,

        // Optional early warning before a configured mileage threshold. 0 disables the
        // mileage "upcoming" state; due and overdue are always reported.
        'upcoming_km' => (int) env('FLEET_MAINTENANCE_UPCOMING_KM', 0),

        // Local time (app timezone) at which fleet:maintenance-reminders runs each day.
        'reminder_time' => env('FLEET_MAINTENANCE_REMINDER_TIME', '06:00'),
    ],
];
