<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Driver Assignment Criteria
    |--------------------------------------------------------------------------
    |
    | Hospital fleet policy, not a statutory requirement. Every rule blocks a
    | reservation or dispatch assignment (including emergencies and Clinical 1
    | requests); there is no override. Missing records block as well.
    |
    */

    // Whole years since the driver's recorded driving start date, counted at the trip start.
    'minimum_experience_years' => [
        'default' => (int) env('FLEET_DRIVER_MIN_EXPERIENCE_YEARS', 0),
        'by_vehicle_type' => [
            'Ambulance' => (int) env('FLEET_DRIVER_MIN_AMBULANCE_EXPERIENCE_YEARS', 2),
        ],
    ],

    // Trips separated by less than the minimum rest belong to one duty period, whose total
    // trip time may not exceed the maximum. Completed trips count with their actual times.
    'workload' => [
        'max_duty_hours' => (int) env('FLEET_DRIVER_MAX_DUTY_HOURS', 10),
        'min_rest_hours' => (int) env('FLEET_DRIVER_MIN_REST_HOURS', 8),
    ],
];
