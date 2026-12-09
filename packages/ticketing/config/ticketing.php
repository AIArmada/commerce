<?php

declare(strict_types=1);

return [
    'defaults' => [
        'currency' => env('TICKETING_CURRENCY', env('COMMERCE_CURRENCY', 'MYR')),
        'pass_no_prefix' => env('TICKETING_PASS_NO_PREFIX', 'PASS-'),
    ],
    'ticketable_types' => [],
    'allowed_ticketable_types' => [],
    'transfers' => [
        'bulk_max_size' => env('TICKETING_BULK_TRANSFER_MAX', 100),
    ],
    'issuance' => [
        'max_quantity' => env('TICKETING_MAX_ISSUE_QUANTITY', 500),
    ],
    'holders' => [
        'allowed_types' => [],
    ],
    'cart' => [
        'max_participants' => env('TICKETING_MAX_PARTICIPANTS', 100),
    ],
    'notifications' => [
        'ticket' => [
            'enabled' => true,
        ],
        'transfer' => [
            'enabled' => true,
        ],
    ],
    'features' => [
        'auto_issue_passes' => env('TICKETING_AUTO_ISSUE_PASSES', true),
        'auto_revoke_passes_on_order_terminal' => env('TICKETING_AUTO_REVOKE_PASSES_ON_ORDER_TERMINAL', true),
    ],
    'owner' => [
        'enabled' => env('TICKETING_OWNER_ENABLED'),
        'include_global' => env('TICKETING_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('TICKETING_OWNER_AUTO_ASSIGN'),
    ],
];
