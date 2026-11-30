<?php

declare(strict_types=1);

return [
    // Explicit allow-list of polymorphic Eloquent Buyable component classes.
    // Example: ['booking_type' => App\\Models\\BookingType::class].
    'composite_buyable_types' => [],
    /* Database */
    'database' => [
        'table_prefix' => 'product_',
        'json_column_type' => env('PRODUCTS_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => [
            'products' => 'products',
            'variants' => 'product_variants',
            'product_components' => 'product_components',
            'options' => 'product_options',
            'option_values' => 'product_option_values',
            'variant_options' => 'product_variant_options',
            'categories' => 'product_categories',
            'category_product' => 'category_product',
            'collections' => 'product_collections',
            'collection_product' => 'collection_product',
            'attributes' => 'product_attributes',
            'attribute_groups' => 'product_attribute_groups',
            'attribute_values' => 'product_attribute_values',
            'attribute_sets' => 'product_attribute_sets',
            'attribute_attribute_group' => 'product_attribute_attribute_group',
            'attribute_attribute_set' => 'product_attribute_attribute_set',
            'attribute_group_attribute_set' => 'product_attribute_group_attribute_set',
        ],
    ],

    /* Defaults */
    'defaults' => [
        'currency' => 'MYR',
    ],

    /* Features / Behavior */
    'owner' => [
        'enabled' => env('PRODUCTS_OWNER_ENABLED'),
        'include_global' => env('PRODUCTS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('PRODUCTS_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'features' => [

        'variants' => [
            'sku_pattern' => '{parent_sku}-{option_codes}',
            'max_generated' => 200,
            'queue_threshold' => 50,
        ],
    ],

    'media' => [
        'collections' => [
            'gallery' => [
                'limit' => 20,
                'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            ],
            'hero' => [
                'limit' => 1,
                'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            ],
            'icon' => [
                'limit' => 1,
                'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            ],
            'banner' => [
                'limit' => 1,
                'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            ],
            'videos' => [
                'limit' => 5,
                'mimes' => ['video/mp4', 'video/webm'],
            ],
            'documents' => [
                'limit' => 10,
                'mimes' => ['application/pdf'],
            ],
            'variant_images' => [
                'limit' => 10,
                'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
            ],
        ],
        'conversions' => [
            'thumbnail' => [
                'width' => 150,
                'height' => 150,
                'sharpen' => 10,
            ],
            'card' => [
                'width' => 400,
                'height' => 400,
            ],
            'detail' => [
                'width' => 800,
                'height' => 800,
            ],
            'zoom' => [
                'width' => 1600,
                'height' => 1600,
            ],
            'webp-card' => [
                'width' => 400,
                'height' => 400,
            ],
        ],
    ],

    'seo' => [
        'slug_max_length' => 100,
    ],
];
