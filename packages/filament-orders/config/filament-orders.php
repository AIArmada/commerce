<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Sales',
        'sort' => 1,
    ],

    'pages' => [
        'timeline' => true,
        'fulfillment' => true,
        'navigation_sort' => [
            'fulfillment' => 5,
            'timeline' => 6,
        ],
    ],

    'payment_gateways' => [
        'stripe' => 'Stripe',
        'chip' => 'CHIP',
        'manual' => 'Manual',
    ],

    'features' => [
        'enable_invoice_download' => true,
    ],
];
