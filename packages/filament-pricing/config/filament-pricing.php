<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Pricing',
        'settings_group' => 'Settings',
    ],

    'authorization' => [
        'settings_ability' => 'pricing.manage-settings',
    ],

    'resources' => [
        'navigation_sort' => [
            'price_lists' => 1,
        ],
    ],

    'pages' => [
        'navigation_sort' => [
            'settings' => 10,
            'price_simulator' => 99,
        ],
    ],
];
