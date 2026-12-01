<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Billing',
        'sort' => 50,
    ],

    'tables' => [
        'polling_interval' => '45s',
        'date_format' => 'M d, Y',
    ],

    'features' => [
        'dashboard' => true,
        'subscriptions' => true,
        'invoices' => true,
        'gateway_management' => false,
        'customer_portal' => false,
    ],

    'resources' => [
        'navigation_sort' => [
            'subscriptions' => 10,
            'invoices' => 20,
        ],
    ],

    'pages' => [
        'navigation_sort' => [
            'billing_dashboard' => 0,
            'gateway_management' => 50,
            'gateway_setup' => 100,
        ],
    ],

    'currency' => [
        'base' => 'MYR',
        'display_converted' => false,
        'conversion_rates' => [
            'MYR' => 4.70,
            'USD' => 1.00,
        ],
    ],

    'billing_portal' => [
        'enabled' => false,
        'panel_id' => 'billing',
        'path' => 'billing',
        'brand_name' => env('FILAMENT_CASHIER_BRAND_NAME', 'Billing Portal'),
        'primary_color' => env('FILAMENT_CASHIER_PRIMARY_COLOR', '#6366f1'),
        'auth_guard' => 'web',
        'login_enabled' => true,
        'navigation_sort' => [
            'overview' => 0,
            'subscriptions' => 1,
            'payment_methods' => 2,
            'invoices' => 3,
        ],
        'features' => [
            'subscriptions' => true,
            'payment_methods' => true,
            'invoices' => true,
            'gateway_switching' => false,
        ],
    ],
];
