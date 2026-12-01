<?php

declare(strict_types=1);

return [
    'database' => [
        'table_prefix' => env('CASHIER_CHIP_TABLE_PREFIX', 'cashier_chip_'),
        'json_column_type' => env('CASHIER_CHIP_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => (static function (): array {
            $prefix = env('CASHIER_CHIP_TABLE_PREFIX', 'cashier_chip_');

            return [
                'subscriptions' => $prefix . 'subscriptions',
                'subscription_items' => $prefix . 'subscription_items',
                'payment_methods' => $prefix . 'payment_methods',
                'renewal_attempts' => $prefix . 'renewal_attempts',
            ];
        })(),
    ],

    'currency' => env('CASHIER_CHIP_CURRENCY', 'MYR'),
    'currency_locale' => env('CASHIER_CHIP_CURRENCY_LOCALE', 'ms_MY'),

    'owner' => [
        'enabled' => env('CASHIER_CHIP_OWNER_ENABLED'),
        'include_global' => env('CASHIER_CHIP_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('CASHIER_CHIP_OWNER_AUTO_ASSIGN_ON_CREATE'),
        'validate_billable_owner' => env('CASHIER_CHIP_OWNER_VALIDATE_BILLABLE_OWNER', true),
        'customer_resolver' => null,
    ],

    'rate_limits' => [
        'charges_per_minute' => env('CASHIER_CHIP_CHARGES_PER_MINUTE', 30),
    ],

    'billing' => [
        'max_amount_minor' => 100_000_000,
    ],

    'integrations' => [
        'vouchers' => [
            'enabled' => null,
        ],
    ],

    'path' => env('CASHIER_CHIP_PATH', 'chip'),

    'webhooks' => [
        'secret' => env('CHIP_WEBHOOK_SECRET'),
    ],

    'redirects' => [
        'allowed_hosts' => [],
    ],

    'invoices' => [
        'renderer' => env('CASHIER_CHIP_INVOICE_RENDERER'),
        'paper' => env('CASHIER_CHIP_PAPER', 'A4'),
        'vendor_address' => env('CASHIER_CHIP_INVOICE_VENDOR_ADDRESS'),
    ],

];
