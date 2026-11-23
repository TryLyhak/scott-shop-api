<?php

return [
    // Only these URL paths use CORS rules
    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    // Angular dev addresses. In production we will set CORS_ALLOWED_ORIGINS in .env
    'allowed_origins' => explode(',', env(
        'CORS_ALLOWED_ORIGINS',
        'http://localhost:4200,http://localhost:4500'
    )),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // We log in with Bearer tokens, not cookies, so this stays false
    'supports_credentials' => false,
];
