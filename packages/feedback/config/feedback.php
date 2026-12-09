<?php

declare(strict_types=1);

return [
    'owner' => [
        'enabled' => env('FEEDBACK_OWNER_ENABLED'),
        'auto_assign_on_create' => env('FEEDBACK_OWNER_AUTO_ASSIGN_ON_CREATE'),
        'include_global' => env('FEEDBACK_OWNER_INCLUDE_GLOBAL'),
        'include_global_templates' => false,
    ],

    'defaults' => [
        'invitation_expiry_days' => 14,
    ],

    'features' => [
        'testimonials' => true,
    ],

    'security' => [
        'invitation_rate_limit' => [
            'max_attempts' => 60,
            'decay_seconds' => 60,
        ],
        'respondent_allowlist' => [],
    ],

    'analytics' => [
        'dashboard_cache_ttl' => 30,
    ],

    'http' => [
        'route_prefix' => 'feedback',
    ],
];
