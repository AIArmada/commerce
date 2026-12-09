<?php

declare(strict_types=1);

return [

    'owner' => [
        'enabled' => env('CUSTOMERS_OWNER_ENABLED'),
        'include_global' => env('CUSTOMERS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('CUSTOMERS_OWNER_AUTO_ASSIGN'),
    ],

    'features' => [

        'segments' => [
            'auto_assign' => env('CUSTOMERS_SEGMENTS_AUTO_ASSIGN', true),
        ],
    ],

    'integrations' => [
        'user_model' => null, // Fallback: config('auth.providers.users.model')
    ],
];
