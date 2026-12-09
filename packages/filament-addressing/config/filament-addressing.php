<?php

declare(strict_types=1);

return [
    'navigation' => [
        'enabled' => true,
        'group' => 'Addressing',
        'sort' => 80,
        'icons' => [
            'countries' => 'heroicon-o-globe-alt',
            'states' => 'heroicon-o-map',
            'cities' => 'heroicon-o-building-office',
            'areas' => 'heroicon-o-map',
            'addresses' => 'heroicon-o-map-pin',
            'snapshots' => 'heroicon-o-document-text',
            'postal_codes' => 'heroicon-o-envelope',
            'resolution_gaps' => 'heroicon-o-exclamation-circle',
        ],
    ],

    'features' => [
        'country_editing' => false,
        'area_import' => true,
        'area_export' => true,
        'address_export' => false,
        'show_source_payload' => false,
        'postal_code_import' => false,
        'postal_code_export' => false,
        'gap_actions' => true,
    ],

    'resources' => [
        'countries' => [
            'enabled' => true,
            'read_only' => true,
            'model' => null,
        ],

        'states' => [
            'enabled' => true,
            'read_only' => false,
            'model' => null,
        ],

        'cities' => [
            'enabled' => true,
            'read_only' => false,
            'model' => null,
        ],

        'areas' => [
            'enabled' => true,
            'read_only' => false,
            'model' => null,
        ],

        'postal_codes' => [
            'enabled' => true,
            'read_only' => false,
            'model' => null,
        ],

        'resolution_gaps' => [
            'enabled' => true,
            'read_only' => false,
            'model' => null,
        ],

        'addresses' => [
            'enabled' => false,
            'read_only' => false,
            'model' => null,
        ],

        'snapshots' => [
            'enabled' => false,
            'model' => null,
        ],
    ],
];
