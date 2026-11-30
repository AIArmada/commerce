<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    */
    'database' => [
        'tables' => [
            'prices' => 'prices',
            'price_lists' => 'price_lists',
            'price_tiers' => 'price_tiers',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'currency' => 'MYR',
    ],

    /*
    |--------------------------------------------------------------------------
    | Features/Behavior
    |--------------------------------------------------------------------------
    */
    'owner' => [
        'enabled' => env('PRICING_OWNER_ENABLED'),
        'include_global' => env('PRICING_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('PRICING_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'features' => [
        'promotional' => [
            'enabled' => env('PRICING_PROMOTIONAL_ENABLED', true),
        ],

    ],
];
