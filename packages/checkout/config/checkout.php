<?php

declare(strict_types=1);
use AIArmada\Checkout\Transformers\NullSessionDataTransformer;
use AIArmada\Customers\Models\Customer;
use AIArmada\Orders\Models\Order;

return [
    'database' => [
        'table_prefix' => env('CHECKOUT_TABLE_PREFIX', env('COMMERCE_TABLE_PREFIX', '')),
        'json_column_type' => env('CHECKOUT_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => [
            'checkout_sessions' => 'checkout_sessions',
        ],
    ],

    'defaults' => [
        'currency' => env('CHECKOUT_CURRENCY', 'MYR'),
        'session_ttl' => 60 * 60 * 24, // 24 hours
        'session_query_param' => 'session', // Query param name for session ID
        'shipping_rate' => env('CHECKOUT_DEFAULT_SHIPPING_RATE', 1000), // Fallback shipping rate in cents
    ],

    'models' => [
        'customer' => Customer::class,
        'order' => Order::class,
    ],

    'transformers' => [
        'billing' => NullSessionDataTransformer::class,
        'shipping' => NullSessionDataTransformer::class,
    ],

    'steps' => [
        'enabled' => [
            'validate_cart' => true,
            'resolve_customer' => true,
            'calculate_pricing' => true,
            'apply_discounts' => true,
            'calculate_shipping' => true,
            'calculate_tax' => true,
            'reserve_inventory' => true,
            'reserve_scoped_capacity' => true,
            'commit_scoped_capacity' => true,
            'process_payment' => true,
            'persist_customer' => true,
            'create_order' => true,
            'dispatch_documents' => true,
        ],
        'order' => [
            'validate_cart',
            'resolve_customer',
            'calculate_pricing',
            'apply_discounts',
            'calculate_shipping',
            'calculate_tax',
            'reserve_inventory',
            'reserve_scoped_capacity',
            'process_payment',
            'persist_customer',
            'create_order',
            'dispatch_documents',
            'commit_scoped_capacity',
        ],
    ],

    'create_order' => [
        'confirm_payment' => true,
    ],

    'owner' => [
        'enabled' => env('CHECKOUT_OWNER_ENABLED'),
        'include_global' => env('CHECKOUT_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('CHECKOUT_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'checkout_actor' => [
        'allowed_types' => [],
    ],

    'integrations' => [
        'scoped_capacity' => ['reservation_ttl' => 900],
        'inventory' => [
            'enabled' => true,
            'validate_stock' => true,
            'reserve_before_payment' => true, // True keeps reserve_inventory before process_payment; false runs it first in the post-payment phase
            'release_on_failure' => true,
            'reservation_ttl' => 60 * 15, // 15 minutes
        ],
        'shipping' => [
            'enabled' => true,
            'require_selection' => true,
            'jnt' => [
                'enabled' => true,
                'auto_detect' => true,
            ],
        ],
        'tax' => [
            'enabled' => false,
        ],
        'promotions' => [
            'enabled' => true,
            'auto_apply' => true,
        ],
        'vouchers' => [
            'enabled' => true,
            'allow_multiple' => false,
        ],
        'chip' => [
            'enabled' => true,
        ],
    ],

    'payment' => [
        'default_gateway' => env('CHECKOUT_DEFAULT_GATEWAY', 'chip'),
        'gateway_priority' => ['chip', 'cashier-chip', 'cashier'],
        'prefer_actor' => (bool) env('CHECKOUT_PREFER_ACTOR', false),
        'retry_limit' => 3,
        'callback_token_ttl' => 60 * 60 * 24,
        'callback_rate_limit' => [
            'max_attempts' => 10,
            'decay_seconds' => 60,
        ],

        'gateways' => [
            'cashier' => [
                'enabled' => true,
            ],
            'cashier-chip' => [
                'enabled' => true,
            ],
            'chip' => [
                'enabled' => true,
            ],
        ],
    ],

    'routes' => [
        'enabled' => env('CHECKOUT_ROUTES_ENABLED', true),
        'prefix' => env('CHECKOUT_ROUTE_PREFIX', 'checkout'),
        'middleware' => ['web'],

        // Payment callback routes (user redirects from gateway)
        'callbacks' => [
            'success' => [
                'chip' => 'payment/chip/success',
                'cashier-chip' => 'payment/cashier-chip/success',
                'cashier' => 'payment/cashier/success',
            ],
            'failure' => [
                'chip' => 'payment/chip/failure',
                'cashier-chip' => 'payment/cashier-chip/failure',
                'cashier' => 'payment/cashier/failure',
            ],
            'cancel' => [
                'chip' => 'payment/chip/cancel',
                'cashier-chip' => 'payment/cashier-chip/cancel',
                'cashier' => 'payment/cashier/cancel',
            ],
        ],

        'webhook_prefix' => env('CHECKOUT_WEBHOOK_PREFIX', 'webhooks'),
        'webhook_middleware' => ['api'],
        'webhooks' => [
            'chip' => [
                'path' => 'chip',
                'config' => 'checkout.webhook.chip',
                'gateways' => ['chip', 'cashier-chip'],
            ],
            'stripe' => [
                'path' => 'stripe',
                'config' => 'checkout.webhook.stripe',
                'gateways' => ['cashier'],
            ],
        ],
    ],

    'redirects' => [
        'success' => env('CHECKOUT_REDIRECT_SUCCESS', '/orders/{order_id}'),
        'failure' => env('CHECKOUT_REDIRECT_FAILURE', '/checkout/failed'),
        'cancel' => env('CHECKOUT_REDIRECT_CANCEL', '/checkout/cancelled'),
    ],

    'response_mode' => 'redirect',

    'views' => [
        'enabled' => true,
        'layout' => 'layouts.app',
        'routes' => [
            'success' => 'checkout::success',
            'failure' => 'checkout::failure',
            'cancel' => 'checkout::cancel',
        ],
    ],

    'webhooks' => [
        'verify_signature' => env('CHECKOUT_WEBHOOK_VERIFY_SIGNATURE', true),
        'log_channel' => env('CHECKOUT_WEBHOOK_LOG_CHANNEL'),
        'stripe' => [
            'secret' => env('CHECKOUT_STRIPE_WEBHOOK_SECRET'),
        ],
    ],

    'documents' => [
        'queue' => env('CHECKOUT_DOCUMENTS_QUEUE', 'default'),
        'generate_invoice' => env('CHECKOUT_DOCUMENTS_GENERATE_INVOICE', false),
        'generate_receipt' => env('CHECKOUT_DOCUMENTS_GENERATE_RECEIPT', false),
    ],
];
