<?php

// Payment settings, read from the .env file
return [
    // sandbox = no real money, fake QR codes.
    // Live drivers are added later, when merchant credentials exist.
    'mode' => env('PAYMENT_MODE', 'sandbox'),

    // How many minutes a customer has to pay an online order before it is cancelled
    'window_minutes' => (int) env('PAYMENT_WINDOW_MINUTES', 15),

    // Secret used to sign sandbox payment confirmations (step 23b)
    'sandbox_secret' => env('PAYMENT_SANDBOX_SECRET'),

    // The online payment methods (cash on delivery needs no gateway)
    'methods' => ['khqr', 'aba', 'acleda'],
];
