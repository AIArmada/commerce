<?php

declare(strict_types=1);

return [

    'shipping_methods' => [
        'standard' => 'Standard',
        'express' => 'Express',
        'overnight' => 'Overnight',
        'pickup' => 'Self Pickup',
    ],

    'features' => [
        'enable_fulfillment_queue' => true,
    ],

    'fulfillment' => [
        'urgent_threshold_hours' => 48,
        'old_threshold_hours' => 24,
    ],

    'navigation' => [
        'group' => 'Shipping',
        'sort' => 40,
    ],

    'pages' => [
        'navigation_sort' => [
            'dashboard' => 0,
            'fulfillment_queue' => 1,
            'manifest' => 5,
        ],
    ],

    'resources' => [
        'navigation_sort' => [
            'shipments' => 1,
            'zones' => 2,
            'rates' => 3,
            'returns' => 3,
        ],
    ],
];
