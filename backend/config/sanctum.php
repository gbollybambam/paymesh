<?php

declare(strict_types=1);

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

$dashboardUrls = array_filter([
    (string) env('DASHBOARD_URL', env('APP_URL', 'http://localhost')),
    ...array_map(
        'trim',
        explode(',', (string) env('DASHBOARD_ADDITIONAL_ORIGINS', '')),
    ),
]);
$dashboardDomains = array_map(static function (string $url): string {
    $host = parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);

    return is_string($host)
        ? $host.($port === null ? '' : ':'.$port)
        : '';
}, $dashboardUrls);

return [
    'stateful' => array_values(array_unique(array_filter([
        ...explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
            '%s%s',
            'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
            Sanctum::currentApplicationUrlWithPort(),
        ))),
        ...$dashboardDomains,
    ]))),
    'guard' => ['web'],
    'expiration' => null,
    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),
    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],
];
