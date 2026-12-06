<?php

return [
    'enabled' => env('CLINICAL1_INTEGRATION_ENABLED', false),
    'inbound_enabled' => env('CLINICAL1_INBOUND_ENABLED', false),
    'preview_enabled' => env('CLINICAL1_PREVIEW_ENABLED', false),
    'reservation_creation_enabled' => env('CLINICAL1_RESERVATION_CREATION_ENABLED', false),
    'transport_milestones_enabled' => env('CLINICAL1_TRANSPORT_MILESTONES_ENABLED', false),
    'cancellation_enabled' => env('CLINICAL1_CANCELLATION_ENABLED', false),
    'lifecycle_delivery_approved' => env('CLINICAL1_LIFECYCLE_DELIVERY_APPROVED', false),
    'boarding_delivery_approved' => env('CLINICAL1_BOARDING_DELIVERY_APPROVED', false),
    'external_locations' => json_decode((string) env('CLINICAL1_EXTERNAL_LOCATIONS', '{}'), true),

    'inbound_keys' => json_decode((string) env('CLINICAL1_INBOUND_KEYS', '{}'), true),
    'inbound_trusted_proxies' => array_filter(array_map('trim', explode(',', (string) env('CLINICAL1_INBOUND_TRUSTED_PROXIES', '')))),
    'verified_zones' => json_decode((string) env('CLINICAL1_VERIFIED_ZONES', '{}'), true),
    'verified_vehicles' => json_decode((string) env('CLINICAL1_VERIFIED_VEHICLES', '{}'), true),

    'verified_routes' => json_decode((string) env('CLINICAL1_VERIFIED_ROUTES', '{}'), true),
    'status_outbox_enabled' => env('CLINICAL1_STATUS_OUTBOX_ENABLED', false),
    'status_webhook_enabled' => env('CLINICAL1_STATUS_WEBHOOK_ENABLED', false),
    'api_base_url' => env('CLINICAL1_API_BASE_URL'),
    'webhook_api_key' => env('CLINICAL1_WEBHOOK_API_KEY'),
    'webhook_signing_secret' => env('CLINICAL1_WEBHOOK_SIGNING_SECRET'),
];
