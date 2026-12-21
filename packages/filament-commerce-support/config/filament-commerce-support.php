<?php

declare(strict_types=1);

return [

    'navigation' => [
        'enabled' => env('FILAMENT_COMMERCE_NAVIGATION_ENABLED', true),
        'group' => 'Commerce',
        'settings_group' => 'Settings',
        'sort' => 100,
        'permission' => 'commerce-navigation.manage',
        'icons' => [
            'currencies' => 'heroicon-o-currency-dollar',
            'languages' => 'heroicon-o-language',
            'timezones' => 'heroicon-o-globe-alt',
        ],
    ],

    'exchange_rates' => [
        'enabled' => env('FILAMENT_COMMERCE_EXCHANGE_RATES_ENABLED', true),
        'permission' => 'exchange-rates.manage',
        'sort' => 101,
    ],

    'resources' => [
        'currencies' => [
            'enabled' => true,
            'read_only' => true,
        ],
        'languages' => [
            'enabled' => true,
            'read_only' => true,
        ],
        'timezones' => [
            'enabled' => true,
            'read_only' => true,
        ],
    ],
];
