<?php

declare(strict_types=1);

$dashboardOrigins = array_values(array_unique(array_filter([
    rtrim(trim((string) env('DASHBOARD_URL', env('APP_URL', 'http://localhost'))), '/'),
    ...array_map(
        static fn (string $origin): string => rtrim(trim($origin), '/'),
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
