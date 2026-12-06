<?php

return [
    'preparation_enabled' => env('FINANCE_EXPENSE_PREPARATION_ENABLED', false) === true,
    'write_enabled' => env('FINANCE_EXPENSE_WRITE_ENABLED', false) === true,
    'status_read_enabled' => env('FINANCE_EXPENSE_STATUS_READ_ENABLED', false) === true,
    'instance_namespace' => env('FINANCE_EXPENSE_INSTANCE_NAMESPACE', ''),
    'pilot_permissions' => json_decode((string) env('FINANCE_EXPENSE_PILOT_PERMISSIONS', '{}'), true),
    'readiness_verified' => env('FINANCE_EXPENSE_READINESS_VERIFIED', false) === true,
    'evidence_delivery_enabled' => env('FINANCE_EXPENSE_EVIDENCE_DELIVERY_ENABLED', false) === true,
    'auto_sync_enabled' => env('FINANCE_EXPENSE_AUTO_SYNC_ENABLED', false) === true,
    'api_base_url' => env('FINANCE_EXPENSE_API_BASE_URL', ''),
    'api_key' => env('FINANCE_EXPENSE_OUTBOUND_API_KEY', ''),
    'cost_center_code' => env('FINANCE_EXPENSE_COST_CENTER_CODE', 'FLEET-01'),
    'timeout' => env('FINANCE_EXPENSE_API_TIMEOUT_SECONDS', 30),
    'connect_timeout' => env('FINANCE_EXPENSE_API_CONNECT_TIMEOUT_SECONDS', 5),
    'evidence_base_url' => env('FINANCE_EXPENSE_EVIDENCE_BASE_URL', 'https://fleet.djnrmhs.com'),
    'evidence_ttl' => env('FINANCE_EXPENSE_EVIDENCE_URL_TTL_MINUTES', 30),
    'trusted_evidence_proxies' => json_decode((string) env('FINANCE_EXPENSE_EVIDENCE_TRUSTED_PROXIES', '[]'), true),
    'clamav_socket' => env('FINANCE_EXPENSE_CLAMAV_SOCKET', ''),
    'scan_timeout' => env('FINANCE_EXPENSE_SCAN_TIMEOUT_SECONDS', 8),
    'screening_max_age_hours' => 24,
];
