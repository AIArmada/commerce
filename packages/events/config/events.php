<?php

declare(strict_types=1);

use AIArmada\Customers\Models\Customer;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;

$appName = env('APP_NAME', 'Laravel');

return [

    'models' => [
        'event' => null,
        'occurrence' => null,
        'session' => null,
        'registration' => null,
        'registration_participant' => null,
        'registration_question' => null,
        'attendance' => null,
        'walk_in' => null,
        'headcount_log' => null,
        'submission' => null,
        'escalation' => null,
        'approval_request' => null,
        'management_assignment' => null,
        'change_log' => null,
        'update' => null,
        'search_document' => null,
        'venue' => null,
        'venue_space' => null,
        'location' => null,
        'facility' => null,
        'classification' => null,
        'attribute' => null,
        'audience' => null,
    ],

    'owner' => [
        'enabled' => env('EVENTS_OWNER_ENABLED'),
        'include_global' => env('EVENTS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('EVENTS_OWNER_AUTO_ASSIGN'),
    ],

    'features' => [
        'auto_issue_passes' => env('EVENTS_AUTO_ISSUE_PASSES', true),
        'auto_allocate_seats' => env('EVENTS_AUTO_ALLOCATE_SEATS', true),
        'auto_revoke_passes_on_cancel' => env('EVENTS_AUTO_REVOKE_PASSES_ON_CANCEL', true),
        'free_only' => [
            'default_registration_mode' => env('EVENTS_DEFAULT_REGISTRATION_MODE', 'required'),
            'auto_issue_passes_for_free' => env('EVENTS_AUTO_ISSUE_PASSES_FOR_FREE', true),
            'auto_derive_pricing_from_ticket_types' => env('EVENTS_AUTO_DERIVE_PRICING', true),
            'open_door_mode' => env('EVENTS_OPEN_DOOR_MODE', 'block'),
        ],
        'enforce_scope_capacity_on_paid_registrations' => (bool) env('EVENTS_ENFORCE_SCOPE_CAPACITY_PAID', false),
        'commerce' => [
            'default_pricing_mode' => env('EVENTS_DEFAULT_PRICING_MODE', 'free'),
            'refunds_enabled_by_default' => (bool) env('EVENTS_REFUNDS_ENABLED_BY_DEFAULT', false),
            'refund_self_service_hours' => (int) env('EVENTS_REFUND_SELF_SERVICE_HOURS', 48),
        ],
    ],

    'defaults' => [
        'currency' => env('EVENTS_DEFAULT_CURRENCY', env('TICKETING_CURRENCY', env('COMMERCE_CURRENCY', 'MYR'))),
        'timezone' => env('EVENTS_TIMEZONE', env('APP_TIMEZONE', 'UTC')),
    ],

    'media' => [
        'profiles' => [
            'event' => [
                'collections' => [
                    'cover' => [
                        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
                        'responsive' => true,
                        'single_file' => true,
                    ],
                    'poster' => [
                        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
                        'responsive' => true,
                        'single_file' => true,
                    ],
                    'gallery' => [
                        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
                        'responsive' => true,
                    ],
                ],
                'conversions' => [
                    'thumb' => [
                        'collections' => ['cover'],
                        'fit' => 'max',
                        'width' => 1920,
                        'height' => 1080,
                        'sharpen' => 10,
                        'format' => 'webp',
                    ],
                    'poster_thumb' => [
                        'collections' => ['poster'],
                        'fit' => 'max',
                        'width' => 1080,
                        'height' => 1440,
                        'format' => 'webp',
                    ],
                    'gallery_thumb' => [
                        'collections' => ['gallery'],
                        'fit' => 'max',
                        'width' => 1080,
                        'height' => 1080,
                        'sharpen' => 10,
                        'format' => 'webp',
                    ],
                ],
            ],
            'occurrence' => [
                'collections' => [
                    'cover' => [
                        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
                        'responsive' => true,
                        'single_file' => true,
                    ],
                ],
                'conversions' => [
                    'thumb' => [
                        'collections' => ['cover'],
                        'fit' => 'max',
                        'width' => 1920,
                        'height' => 1080,
                        'sharpen' => 10,
                        'format' => 'webp',
                    ],
                ],
            ],
            'session' => [
                'collections' => [
                    'cover' => [
                        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
                        'responsive' => true,
                        'single_file' => true,
                    ],
                ],
                'conversions' => [
                    'thumb' => [
                        'collections' => ['cover'],
                        'fit' => 'max',
                        'width' => 1920,
                        'height' => 1080,
                        'sharpen' => 10,
                        'format' => 'webp',
                    ],
                ],
            ],
        ],
    ],

    'shares' => [
        'route_name' => env('EVENTS_SHARE_ROUTE', 'events.show'),
    ],

    'codes' => [
        'registration_prefix' => env('EVENTS_REGISTRATION_PREFIX', 'REG'),
    ],

    'lifecycle' => [
        'event' => [
            'registration_blocked_statuses' => ['cancelled', 'completed', 'archived', 'expired', 'voided'],
        ],
        'session' => [
            'registration_accepting_statuses' => ['scheduled', 'published', 'live'],
        ],
        'occurrence' => [
            'registration_accepting_statuses' => ['scheduled', 'published', 'live'],
            'check_in_accepting_statuses' => ['scheduled', 'published', 'live'],
            'walk_in_accepting_statuses' => ['scheduled', 'published', 'live'],
        ],
        'registration' => [
            'check_in_allowed_statuses' => ['confirmed'],
            'capacity_blocking_statuses' => ['pending', 'confirmed', 'refund_pending', 'checked_in'],
            'pass_issuance_statuses' => ['confirmed', 'checked_in', 'completed'],
            'terminal_statuses' => ['checked_in', 'cancelled', 'refunded', 'no_show'],
            'auto_promote_waitlist' => env('EVENTS_AUTO_PROMOTE_WAITLIST', false),
        ],
    ],

    'classifications' => ['resolver' => null],
    'references' => ['resolver' => null],
    'timezone' => ['display_timezone_resolver' => null],
    'schedule' => ['resolver' => null],
    'time_expressions' => ['resolver' => null],
    'translations' => ['provider' => null],

    'sync' => [
        'classifications_to_facets' => env('EVENTS_SYNC_CLASSIFICATIONS_TO_FACETS', true),
        'audiences_to_facets' => env('EVENTS_SYNC_AUDIENCES_TO_FACETS', true),
        'build_search_documents' => env('EVENTS_SYNC_BUILD_SEARCH_DOCUMENTS', false),
    ],

    'attribute_sync' => [
        'attribute_keys' => null,
        'audience_types' => null,
        'taxonomy_codes' => null,
    ],

    'search' => [
        'payload_resolver' => null,
        'engine' => null,
        'indexer' => null,
        'relation_provider' => null,
        'queue_indexing' => env('EVENTS_SEARCH_QUEUE_INDEXING', false),
        'queue_connection' => env('EVENTS_SEARCH_QUEUE_CONNECTION'),
        'queue_name' => env('EVENTS_SEARCH_QUEUE_NAME'),
    ],

    'change_notices' => [
        'audience_resolver' => null,
    ],

    'integrations' => [
        'product_model' => class_exists(Product::class) ? Product::class : null,
        'variant_model' => class_exists(Variant::class) ? Variant::class : null,
        'customer_model' => class_exists(Customer::class) ? Customer::class : null,
        'order_model' => class_exists(Order::class) ? Order::class : null,
        'order_item_model' => class_exists(OrderItem::class) ? OrderItem::class : null,
        'inventory_location_model' => class_exists(InventoryLocation::class) ? InventoryLocation::class : null,
        'checkout_intent_resolver' => null,
        'order_item_fulfillment_resolver' => null,
    ],

    'notifications' => [
        'welcome' => [
            'enabled' => (bool) env('EVENTS_WELCOME_NOTIFICATION_ENABLED', true),
            'from_address' => env('EVENTS_WELCOME_FROM_ADDRESS', env('MAIL_FROM_ADDRESS', 'hello@example.com')),
            'from_name' => env('EVENTS_WELCOME_FROM_NAME', env('MAIL_FROM_NAME', $appName)),
            'event_name' => env('EVENTS_WELCOME_EVENT_NAME', $appName),
            'brand_name' => env('EVENTS_WELCOME_BRAND_NAME', $appName),
        ],
    ],

];
