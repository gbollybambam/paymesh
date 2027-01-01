<?php

declare(strict_types=1);

return [
    'current_pepper_version' => env('API_KEY_CURRENT_PEPPER_VERSION', 'v1'),
    'peppers' => [
        'v1' => env('API_KEY_PEPPER_V1'),
    ],
];
