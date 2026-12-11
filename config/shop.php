<?php

// Shop-specific settings, read from the .env file
return [
    'admin_name' => env('SHOP_ADMIN_NAME', 'Super Admin'),
    'admin_email' => env('SHOP_ADMIN_EMAIL'),
    'admin_password' => env('SHOP_ADMIN_PASSWORD'),

    // The Angular shop's address, used in links inside emails (e.g. the password reset link)
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/'),

    // Cambodia's capital and provinces: addresses and delivery zones use these exact names
    'provinces' => [
        'Phnom Penh', 'Banteay Meanchey', 'Battambang', 'Kampong Cham', 'Kampong Chhnang',
        'Kampong Speu', 'Kampong Thom', 'Kampot', 'Kandal', 'Kep', 'Koh Kong', 'Kratie',
        'Mondulkiri', 'Oddar Meanchey', 'Pailin', 'Preah Sihanouk', 'Preah Vihear',
        'Prey Veng', 'Pursat', 'Ratanakiri', 'Siem Reap', 'Stung Treng', 'Svay Rieng',
        'Takeo', 'Tboung Khmum',
    ],
];
