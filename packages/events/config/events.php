<?php

declare(strict_types=1);

use AIArmada\Customers\Models\Customer;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;

$tablePrefix = env('EVENTS_TABLE_PREFIX', '');
$appName = env('APP_NAME', 'Laravel');
$ownerConfig = [
    'enabled' => env('EVENTS_OWNER_ENABLED', true),
    'include_global' => env('EVENTS_OWNER_INCLUDE_GLOBAL', false),
    'auto_assign_on_create' => env('EVENTS_OWNER_AUTO_ASSIGN', true),
];

return [

    /* Model bindings (defaults are registered by each FeatureModule). Occurrence and session bindings must extend the Catalog models. */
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

    /* Database */
    'database' => [
        'json_column_type' => env('EVENTS_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => [
            'events' => env('EVENTS_TABLE_EVENTS', $tablePrefix . 'events'),
            'event_occurrences' => env('EVENTS_TABLE_OCCURRENCES', $tablePrefix . 'event_occurrences'),
            'event_sessions' => env('EVENTS_TABLE_SESSIONS', $tablePrefix . 'event_sessions'),
            'venues' => env('EVENTS_TABLE_VENUES', $tablePrefix . 'venues'),
            'venue_spaces' => $tablePrefix . 'venue_spaces',
            'venue_space_types' => env('EVENTS_TABLE_VENUE_SPACE_TYPES', $tablePrefix . 'venue_space_types'),
            'event_locations' => env('EVENTS_TABLE_LOCATIONS', $tablePrefix . 'event_locations'),
            'facility_types' => env('EVENTS_TABLE_FACILITY_TYPES', $tablePrefix . 'facility_types'),
            'venue_facilities' => env('EVENTS_TABLE_VENUE_FACILITIES', $tablePrefix . 'venue_facilities'),
            'event_facilities' => env('EVENTS_TABLE_EVENT_FACILITIES', $tablePrefix . 'event_facilities'),
            'event_roles' => env('EVENTS_TABLE_ROLES', $tablePrefix . 'event_roles'),
            'event_involvements' => env('EVENTS_TABLE_INVOLVEMENTS', $tablePrefix . 'event_involvements'),
            'event_access_policies' => env('EVENTS_TABLE_ACCESS_POLICIES', $tablePrefix . 'event_access_policies'),
            'event_registrations' => env('EVENTS_TABLE_REGISTRATIONS', $tablePrefix . 'event_registrations'),
            'event_registration_participants' => env('EVENTS_TABLE_REGISTRATION_PARTICIPANTS', $tablePrefix . 'event_registration_participants'),
            'event_registration_answers' => env('EVENTS_TABLE_REGISTRATION_ANSWERS', $tablePrefix . 'event_registration_answers'),
            'event_registration_questions' => env('EVENTS_TABLE_REGISTRATION_QUESTIONS', $tablePrefix . 'event_registration_questions'),
            'event_registration_items' => env('EVENTS_TABLE_REGISTRATION_ITEMS', $tablePrefix . 'event_registration_items'),
            'event_attendances' => env('EVENTS_TABLE_ATTENDANCES', $tablePrefix . 'event_attendances'),
            'event_attendance_logs' => env('EVENTS_TABLE_ATTENDANCE_LOGS', $tablePrefix . 'event_attendance_logs'),
            'event_materials' => env('EVENTS_TABLE_MATERIALS', $tablePrefix . 'event_materials'),
            'event_references' => env('EVENTS_TABLE_REFERENCES', $tablePrefix . 'event_references'),
            'event_links' => env('EVENTS_TABLE_LINKS', $tablePrefix . 'event_links'),
            'event_media' => env('EVENTS_TABLE_MEDIA', $tablePrefix . 'event_media'),
            'event_languages' => env('EVENTS_TABLE_LANGUAGES', $tablePrefix . 'event_languages'),
            'event_audiences' => env('EVENTS_TABLE_AUDIENCES', $tablePrefix . 'event_audiences'),
            'event_audience_profiles' => env('EVENTS_TABLE_AUDIENCE_PROFILES', $tablePrefix . 'event_audience_profiles'),
            'event_eligibility_rules' => env('EVENTS_TABLE_ELIGIBILITY_RULES', $tablePrefix . 'event_eligibility_rules'),
            'event_taxonomies' => env('EVENTS_TABLE_TAXONOMIES', $tablePrefix . 'event_taxonomies'),
            'event_terms' => env('EVENTS_TABLE_TERMS', $tablePrefix . 'event_terms'),
            'event_term_policies' => env('EVENTS_TABLE_TERM_POLICIES', $tablePrefix . 'event_term_policies'),
            'event_classifications' => env('EVENTS_TABLE_CLASSIFICATIONS', $tablePrefix . 'event_classifications'),
            'event_time_expressions' => env('EVENTS_TABLE_TIME_EXPRESSIONS', $tablePrefix . 'event_time_expressions'),
            'event_itineraries' => env('EVENTS_TABLE_ITINERARIES', $tablePrefix . 'event_itineraries'),
            'event_itinerary_items' => env('EVENTS_TABLE_ITINERARY_ITEMS', $tablePrefix . 'event_itinerary_items'),
            'event_series' => env('EVENTS_TABLE_SERIES', $tablePrefix . 'event_series'),
            'event_series_items' => env('EVENTS_TABLE_SERIES_ITEMS', $tablePrefix . 'event_series_items'),
            'event_series_rules' => env('EVENTS_TABLE_SERIES_RULES', $tablePrefix . 'event_series_rules'),
            'event_change_logs' => env('EVENTS_TABLE_CHANGE_LOGS', $tablePrefix . 'event_change_logs'),
            'event_updates' => env('EVENTS_TABLE_UPDATES', $tablePrefix . 'event_updates'),
            'event_update_items' => env('EVENTS_TABLE_UPDATE_ITEMS', $tablePrefix . 'event_update_items'),
            'event_submissions' => env('EVENTS_TABLE_SUBMISSIONS', $tablePrefix . 'event_submissions'),
            'event_submission_logs' => env('EVENTS_TABLE_SUBMISSION_LOGS', $tablePrefix . 'event_submission_logs'),
            'event_submission_attachments' => env('EVENTS_TABLE_SUBMISSION_ATTACHMENTS', $tablePrefix . 'event_submission_attachments'),
            'event_approval_requests' => env('EVENTS_TABLE_APPROVAL_REQUESTS', $tablePrefix . 'event_approval_requests'),
            'event_management_assignments' => env('EVENTS_TABLE_MANAGEMENT_ASSIGNMENTS', $tablePrefix . 'event_management_assignments'),
            'event_management_assignment_requests' => env('EVENTS_TABLE_MANAGEMENT_ASSIGNMENT_REQUESTS', $tablePrefix . 'event_management_assignment_requests'),
            'event_attributes' => env('EVENTS_TABLE_ATTRIBUTES', $tablePrefix . 'event_attributes'),
            'event_revisions' => env('EVENTS_TABLE_REVISIONS', $tablePrefix . 'event_revisions'),
            'event_search_documents' => env('EVENTS_TABLE_SEARCH_DOCUMENTS', $tablePrefix . 'event_search_documents'),
            'event_recurrence_rules' => env('EVENTS_TABLE_RECURRENCE_RULES', $tablePrefix . 'event_recurrence_rules'),
            'event_availability_blocks' => env('EVENTS_TABLE_AVAILABILITY_BLOCKS', $tablePrefix . 'event_availability_blocks'),
            'event_templates' => env('EVENTS_TABLE_TEMPLATES', $tablePrefix . 'event_templates'),
            'event_template_items' => env('EVENTS_TABLE_TEMPLATE_ITEMS', $tablePrefix . 'event_template_items'),

            // Event-domain organizer profiles. Tenant organizations live in aiarmada/organizations.
            'event_organizers' => env('EVENTS_TABLE_EVENT_ORGANIZERS', $tablePrefix . 'event_organizers'),

            'event_walk_ins' => env('EVENTS_TABLE_WALK_INS', $tablePrefix . 'event_walk_ins'),
            'event_headcount_logs' => env('EVENTS_TABLE_HEADCOUNT_LOGS', $tablePrefix . 'event_headcount_logs'),

            'event_verifications' => env('EVENTS_TABLE_VERIFICATIONS', $tablePrefix . 'event_verifications'),

            'event_escalations' => env('EVENTS_TABLE_ESCALATIONS', $tablePrefix . 'event_escalations'),
            'event_reports' => env('EVENTS_TABLE_REPORTS', $tablePrefix . 'event_reports'),
            'event_moderation_actions' => env('EVENTS_TABLE_MODERATION_ACTIONS', $tablePrefix . 'event_moderation_actions'),
        ],
    ],

    /* Features / Behavior */
    'features' => [
        'auto_issue_passes' => env('EVENTS_AUTO_ISSUE_PASSES', true),
        'auto_allocate_seats' => env('EVENTS_AUTO_ALLOCATE_SEATS', true),
        'auto_revoke_passes_on_cancel' => env('EVENTS_AUTO_REVOKE_PASSES_ON_CANCEL', true),
        'owner' => $ownerConfig,
        'free_only' => [
            'default_registration_mode' => env('EVENTS_DEFAULT_REGISTRATION_MODE', 'required'),
            'auto_issue_passes_for_free' => env('EVENTS_AUTO_ISSUE_PASSES_FOR_FREE', true),
            'auto_derive_pricing_from_ticket_types' => env('EVENTS_AUTO_DERIVE_PRICING', true),
            'open_door_mode' => env('EVENTS_OPEN_DOOR_MODE', 'block'),
        ],
        'enforce_scope_capacity_on_paid_registrations' => (bool) env('EVENTS_ENFORCE_SCOPE_CAPACITY_PAID', false),
        'commerce' => [
            'refunds_enabled_by_default' => (bool) env('EVENTS_REFUNDS_ENABLED_BY_DEFAULT', false),
            'refund_self_service_hours' => (int) env('EVENTS_REFUND_SELF_SERVICE_HOURS', 48),
        ],
    ],

    /* Defaults */
    'defaults' => [
        'currency' => env('EVENTS_DEFAULT_CURRENCY', env('TICKETING_CURRENCY', env('COMMERCE_CURRENCY', 'MYR'))),
        'timezone' => env('EVENTS_TIMEZONE', env('APP_TIMEZONE', 'UTC')),
    ],

    /* Media Library profiles */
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

    /* Shares */
    'shares' => [
        'route_name' => env('EVENTS_SHARE_ROUTE', 'events.show'),
    ],

    /* Codes */
    'codes' => [
        'registration_prefix' => env('EVENTS_REGISTRATION_PREFIX', 'REG'),
    ],

    /* Lifecycle configuration */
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

    /* Resolvers (extensibility seams) */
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

    /* Integrations */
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

    /* Notifications */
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
