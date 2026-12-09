<?php

declare(strict_types=1);

return [
    'holds' => [
        'ttl_minutes' => (int) env('SEATING_HOLD_TTL_MINUTES', 15),
    ],

    'owner' => [
        'enabled' => env('SEATING_OWNER_ENABLED'),
        'include_global' => env('SEATING_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('SEATING_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'scheduling' => [
        'release_expired_holds' => env('SEATING_RELEASE_EXPIRED_HOLDS', true),
    ],
];
