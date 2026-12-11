<?php

// Payment settings, read from the .env file
return [
    // simulated  = a pretend bank (fake QR codes, demo "pay" button). Never works when APP_ENV=production.
    // sandbox    = the real PayWay test system: real QR codes, no real money.
    // production = real money with the live PayWay keys.
    // A method whose provider has no keys (or no driver, like ACLEDA) is simply not offered.
    'mode' => env('PAYMENT_MODE', 'simulated'),

    // How many minutes a customer has to pay an online order before it is cancelled
    'window_minutes' => (int) env('PAYMENT_WINDOW_MINUTES', 15),

    // Secret used to sign the simulated bank's confirmations (step 23b)
    'sandbox_secret' => env('PAYMENT_SANDBOX_SECRET'),

    // The order page may ask the provider about one payment at most once every this many seconds
    'check_interval_seconds' => (int) env('PAYMENT_CHECK_INTERVAL_SECONDS', 5),

    // The online payment methods (cash on delivery needs no gateway)
    'methods' => ['khqr', 'aba', 'acleda'],

    // ABA PayWay (https://developer.payway.com.kh). The values live ONLY in .env, never in git.
    // The API key signs every request (HMAC-SHA512). PayWay answers only whitelisted IPs/domains.
    'payway' => [
        'merchant_id' => env('PAYWAY_MERCHANT_ID'),
        'api_key' => env('PAYWAY_API_KEY'),
        // The key that signs PayWay's callbacks. The docs only say "secret key": empty = the API key.
        'callback_key' => env('PAYWAY_CALLBACK_KEY'),
        'sandbox_url' => rtrim((string) env('PAYWAY_SANDBOX_URL', 'https://checkout-sandbox.payway.com.kh'), '/'),
        'production_url' => rtrim((string) env('PAYWAY_PRODUCTION_URL', 'https://checkout.payway.com.kh'), '/'),
        'timeout_seconds' => (int) env('PAYWAY_TIMEOUT_SECONDS', 20),
        // The PUBLIC https address of our callback route, e.g. https://shop.example.com/api/v1/payments/payway/callback
        // Its domain must be whitelisted by PayWay. Empty = PayWay uses the URL saved in the merchant profile.
        // Without any callback the order page still finds the payment by asking PayWay (polling).
        'callback_url' => env('PAYWAY_CALLBACK_URL'),
    ],
];
