<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Shipping',
        'badge_color' => 'primary',
    ],

    'polling_interval' => '30s',

    'tables' => [
        'datetime_format' => 'Y-m-d H:i:s',
    ],

    'infolist' => [
        'tracking_events_limit' => 50,
        'items_limit' => 50,
    ],

    'features' => [
        'orders' => true,
        'tracking_events' => true,
        'webhook_logs' => true,
        'widgets' => true,
        'show_raw_payloads' => false,
    ],

    'resources' => [
        'navigation_sort' => [
            'orders' => 10,
            'tracking_events' => 20,
            'webhook_logs' => 30,
        ],
    ],
];
