<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Vouchers & Discounts',
    ],

    'resources' => [
        'navigation_sort' => [
            'vouchers' => 10,
            'voucher_usage' => 20,
            'voucher_wallets' => 30,
        ],
    ],

    'pages' => [
        'navigation_sort' => [
            'stacking_configuration' => 100,
            'targeting_configuration' => 101,
        ],
    ],

    'polling_interval' => '30s',

    'order_resource' => null,
    'owners' => [],
    'default_currency' => 'MYR',
];
