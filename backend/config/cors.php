<?php

declare(strict_types=1);

$dashboardOrigins = array_values(array_unique(array_filter([
    (string) env('DASHBOARD_URL', env('APP_URL', 'http://localhost')),
    ...array_map(
        'trim',
        explode(',', (string) env('DASHBOARD_ADDITIONAL_ORIGINS', '')),
    ),
])));

return [
    'paths' => ['v1/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $dashboardOrigins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['X-Request-Id'],
    'max_age' => 0,
    'supports_credentials' => true,
];
