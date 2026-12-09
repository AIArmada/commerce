<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\Addressing\Features\PostalCodes\Api\PostalCodeAdminApi;
use AIArmada\Addressing\Features\ResolutionGaps\Api\ResolutionGapAdminApi;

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
            'model' => GeographyAdminApi::COUNTRY_MODEL,
        ],

        'states' => [
            'enabled' => true,
            'read_only' => false,
            'model' => GeographyAdminApi::STATE_MODEL,
        ],

        'cities' => [
            'enabled' => true,
            'read_only' => false,
            'model' => GeographyAdminApi::CITY_MODEL,
        ],

        'areas' => [
            'enabled' => true,
            'read_only' => false,
            'model' => GeographyAdminApi::AREA_MODEL,
        ],

        'postal_codes' => [
            'enabled' => true,
            'read_only' => false,
            'model' => PostalCodeAdminApi::POSTAL_CODE_MODEL,
        ],

        'resolution_gaps' => [
            'enabled' => true,
            'read_only' => false,
            'model' => ResolutionGapAdminApi::RESOLUTION_GAP_MODEL,
        ],

        'addresses' => [
            'enabled' => false,
            'read_only' => false,
            'model' => AddressAdminApi::ADDRESS_MODEL,
        ],

        'snapshots' => [
            'enabled' => false,
            'model' => AddressAdminApi::SNAPSHOT_MODEL,
        ],
    ],
];
