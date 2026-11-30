<?php

declare(strict_types=1);

$tablePrefix = env('TICKETING_TABLE_PREFIX', 'ticket_');

return [
    'database' => [
        'table_prefix' => $tablePrefix,
        'json_column_type' => env('TICKETING_JSON_COLUMN_TYPE', 'json'),
        'tables' => [
            'ticket_types' => env('TICKETING_TICKET_TYPES_TABLE', $tablePrefix . 'types'),
            'ticket_type_components' => env('TICKETING_TICKET_TYPE_COMPONENTS_TABLE', $tablePrefix . 'type_components'),
            'ticket_type_products' => env('TICKETING_TICKET_TYPE_PRODUCTS_TABLE', $tablePrefix . 'type_products'),
            'ticket_type_seating_options' => env('TICKETING_TICKET_TYPE_SEATING_OPTIONS_TABLE', $tablePrefix . 'type_seating_options'),
            'passes' => env('TICKETING_PASSES_TABLE', $tablePrefix . 'passes'),
            'pass_holders' => env('TICKETING_PASS_HOLDERS_TABLE', $tablePrefix . 'pass_holders'),
            'pass_transfers' => env('TICKETING_PASS_TRANSFERS_TABLE', $tablePrefix . 'pass_transfers'),
        ],
    ],
    'defaults' => [
        'currency' => env('TICKETING_CURRENCY', env('COMMERCE_CURRENCY', 'MYR')),
        'pass_no_prefix' => env('TICKETING_PASS_NO_PREFIX', 'PASS-'),
    ],
    'models' => [
        'ticket_type' => null,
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
