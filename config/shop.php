<?php

// Shop-specific settings, read from the .env file
return [
    'admin_name'     => env('SHOP_ADMIN_NAME', 'Super Admin'),
    'admin_email'    => env('SHOP_ADMIN_EMAIL'),
    'admin_password' => env('SHOP_ADMIN_PASSWORD'),
];
