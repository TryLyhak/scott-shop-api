<?php

// Shop-specific settings, read from the .env file
return [
    'admin_name' => env('SHOP_ADMIN_NAME', 'Super Admin'),
    'admin_email' => env('SHOP_ADMIN_EMAIL'),
    'admin_password' => env('SHOP_ADMIN_PASSWORD'),

    // The Angular shop's address, used in links inside emails (e.g. the password reset link)
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/'),

    // The shop's own time zone. Times are STORED in UTC; this is only for what people read
    // as "a day": the date inside an order number and the days of the dashboard chart.
    // Cambodia has no daylight saving, so it is always UTC+7.
    'timezone' => 'Asia/Phnom_Penh',

    // How many days after the delivery a customer can ask to return an order.
    // The help page names this number too: help.returns.policy in the web app's public/i18n/en.json and km.json
    'return_days' => 7,

    // Cambodia's capital and provinces: addresses and delivery zones use these exact names
    'provinces' => [
        'Phnom Penh', 'Banteay Meanchey', 'Battambang', 'Kampong Cham', 'Kampong Chhnang',
        'Kampong Speu', 'Kampong Thom', 'Kampot', 'Kandal', 'Kep', 'Koh Kong', 'Kratie',
        'Mondulkiri', 'Oddar Meanchey', 'Pailin', 'Preah Sihanouk', 'Preah Vihear',
        'Prey Veng', 'Pursat', 'Ratanakiri', 'Siem Reap', 'Stung Treng', 'Svay Rieng',
        'Takeo', 'Tboung Khmum',
    ],
];
