<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'tomtom' => [
        'key' => env('TOMTOM_API_KEY'),
        'planned_departure_enabled' => env('FLEET_ROUTE_PLANNED_DEPARTURE_ENABLED', false) === true,
        'planned_proof_issuance_enabled' => env('FLEET_ROUTE_PLANNED_PROOF_ISSUANCE_ENABLED', false) === true,
        'planned_apply_enabled' => env('FLEET_ROUTE_PLANNED_APPLY_ENABLED', false) === true,
        'planned_save_enabled' => env('FLEET_ROUTE_PLANNED_SAVE_ENABLED', false) === true,
    ],

    'dispatch_recommendations' => [
        'enabled' => env('FLEET_DISPATCH_RECOMMENDATIONS_ENABLED', false) === true,
        'traffic_eta_enabled' => env('FLEET_DISPATCH_RECOMMENDATION_TRAFFIC_ENABLED', false) === true,
    ],

    'route_estimates' => [
        'provenance_recording_enabled' => env('FLEET_ROUTE_PROVENANCE_RECORDING_ENABLED', false) === true,
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        'fallback_model' => env(
            'GEMINI_FALLBACK_MODEL',
            'gemini-3.5-flash-lite'
        ),
    ],

    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
    ],

    'integration_https_probe' => env('INTEGRATION_HTTPS_PROBE'),

    'log1' => [
        'enabled' => env('LOG1_INTEGRATION_ENABLED', false) === true,
        'delivery_booking_enabled' => env('LOG1_DELIVERY_BOOKING_ENABLED', false) === true,
        'internal_route_facilities' => json_decode((string) env('LOG1_INTERNAL_ROUTE_FACILITIES', '[]'), true),
        'delivery_poll_interval_seconds' => (int) env('LOG1_DELIVERY_POLL_INTERVAL_SECONDS', 120),
        'outbound' => [
            'base_url' => env('LOG1_API_BASE_URL'),
            'key' => env('LOG1_OUTBOUND_API_KEY'),
        ],
        'inbound' => [
            'keys' => json_decode((string) env('LOG1_INBOUND_KEYS', '{}'), true),
            'shipment_links' => json_decode((string) env('LOG1_INBOUND_SHIPMENT_LINKS', '{}'), true),
            'trusted_proxies' => array_map('trim', explode(',', (string) env('LOG1_INBOUND_TRUSTED_PROXIES', ''))),
        ],
    ],

    'log2' => [
        'supplier_pickups' => [
            'enabled' => env('LOG2_SUPPLIER_PICKUPS_ENABLED', false) === true,
            'booking_enabled' => env('LOG2_SUPPLIER_PICKUP_BOOKING_ENABLED', false) === true,
            'status_enabled' => env('LOG2_SUPPLIER_PICKUP_STATUS_ENABLED', false) === true,
            'destinations' => json_decode((string) env('LOG2_SUPPLIER_PICKUP_DESTINATIONS', '{}'), true),
            'inbound' => [
                'keys' => json_decode((string) env('LOG2_SUPPLIER_PICKUP_INBOUND_KEYS', '{}'), true),
                'trusted_proxies' => array_map('trim', explode(',', (string) env('LOG2_SUPPLIER_PICKUP_INBOUND_TRUSTED_PROXIES', ''))),
            ],
            'polling_enabled' => env('LOG2_SUPPLIER_PICKUP_POLLING_ENABLED', false) === true,
            'poll_interval_seconds' => (int) env('LOG2_SUPPLIER_PICKUP_POLL_INTERVAL_SECONDS', 120),
            'poll_page_size' => (int) env('LOG2_SUPPLIER_PICKUP_POLL_PAGE_SIZE', 25),
            'poll_max_pages' => (int) env('LOG2_SUPPLIER_PICKUP_POLL_MAX_PAGES', 5),
        ],
    ],

    'finance' => [
        'enabled' => env('FINANCE_INTEGRATION_ENABLED', false) === true,
        'budget_read_enabled' => env('FINANCE_BUDGET_READ_ENABLED', false) === true,
        'expense_write_enabled' => env('FINANCE_EXPENSE_WRITE_ENABLED', false) === true,
        'outbound' => [
            'base_url' => env('FINANCE_API_BASE_URL'),
            'key' => env('FINANCE_OUTBOUND_API_KEY'),
            'timeout' => env('FINANCE_API_TIMEOUT_SECONDS', 10),
            'connect_timeout' => env('FINANCE_API_CONNECT_TIMEOUT_SECONDS', 5),
        ],
        'cost_center_code' => env('FINANCE_COST_CENTER_CODE'),
    ],

    'admin_seed' => [
        'password' => env('ADMIN_SEED_PASSWORD'),
    ],

];
