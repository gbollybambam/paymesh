<?php

declare(strict_types=1);

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

$dashboardUrl = (string) env('DASHBOARD_URL', env('APP_URL', 'http://localhost'));
$dashboardHost = parse_url($dashboardUrl, PHP_URL_HOST);
$dashboardPort = parse_url($dashboardUrl, PHP_URL_PORT);
$dashboardDomain = is_string($dashboardHost)
    ? $dashboardHost.($dashboardPort === null ? '' : ':'.$dashboardPort)
    : '';

return [
    'stateful' => array_values(array_unique(array_filter([
        ...explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
            '%s%s',
            'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
            Sanctum::currentApplicationUrlWithPort(),
        ))),
        $dashboardDomain,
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
