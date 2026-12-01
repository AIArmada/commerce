<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    */
    'database' => [
        'json_column_type' => env('PROMOTIONS_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => [
            'promotions' => 'promotions',
            'promotionables' => 'promotionables',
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
    | Features
    |--------------------------------------------------------------------------
    */
    'owner' => [
        'enabled' => env('PROMOTIONS_OWNER_ENABLED'),
        'include_global' => env('PROMOTIONS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('PROMOTIONS_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

];
