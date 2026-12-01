<?php

declare(strict_types=1);

return [

    'features' => [
        'zones' => true,
        'classes' => true,
        'rates' => true,
        'exemptions' => true,
        'widgets' => true,
        'settings_page' => true,
    ],

    'certificates' => [
        'disk' => env('TAX_CERTIFICATES_DISK', 'local'),
        'directory' => 'tax-exemptions',
    ],

    'navigation' => [
        'group' => 'Tax',
        'settings_group' => 'Settings',
    ],

    'resources' => [
        'navigation_sort' => [
            'zones' => 1,
            'classes' => 2,
            'rates' => 2,
            'exemptions' => 4,
        ],
    ],

    'pages' => [
        'navigation_sort' => [
            'settings' => 11,
        ],
    ],
];
