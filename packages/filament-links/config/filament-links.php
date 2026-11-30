<?php

declare(strict_types=1);

return [
    /* Explicitly allow staff roles; an empty list denies resource access. */
    'staff_roles' => [],

    /* Subject models whose tracked links are managed by another workflow. */
    'protected_subject_types' => null,

    /* Navigation */
    'navigation' => [
        'group' => 'Links',
    ],

    /* Features */
    'features' => [
        'links' => true,
    ],

    /* Resources */
    'resources' => [
        'navigation_sort' => [
            'links' => 10,
        ],
    ],
];
