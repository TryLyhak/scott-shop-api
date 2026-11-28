<?php

// Shop-specific settings, read from the .env file
return [
    'admin_name'     => env('SHOP_ADMIN_NAME', 'Super Admin'),
    'admin_email'    => env('SHOP_ADMIN_EMAIL'),
    'admin_password' => env('SHOP_ADMIN_PASSWORD'),

    // Cambodia's capital and provinces: addresses and delivery zones use these exact names
    'provinces' => [
        'Phnom Penh', 'Banteay Meanchey', 'Battambang', 'Kampong Cham', 'Kampong Chhnang',
        'Kampong Speu', 'Kampong Thom', 'Kampot', 'Kandal', 'Kep', 'Koh Kong', 'Kratie',
        'Mondulkiri', 'Oddar Meanchey', 'Pailin', 'Preah Sihanouk', 'Preah Vihear',
        'Prey Veng', 'Pursat', 'Ratanakiri', 'Siem Reap', 'Stung Treng', 'Svay Rieng',
        'Takeo', 'Tboung Khmum',
    ],
];