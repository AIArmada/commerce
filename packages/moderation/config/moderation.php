<?php

declare(strict_types=1);

return [

    'owner' => [
        'enabled' => env('MODERATION_OWNER_ENABLED'),
        'include_global' => env('MODERATION_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('MODERATION_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'defaults' => [
        'block_duration_days' => (int) env('MODERATION_BLOCK_DURATION_DAYS', 30),
    ],

    'actors' => [
        'allowed_types' => [],
    ],

];
