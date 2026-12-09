<?php

declare(strict_types=1);
use AIArmada\Engagement\Notifications\EngagementReminderNotification;

return [

    'defaults' => [
        'follow_notification_level' => env('ENGAGEMENT_DEFAULT_FOLLOW_NOTIFICATION_LEVEL', 'all'),
        'response_visibility' => env('ENGAGEMENT_DEFAULT_RESPONSE_VISIBILITY', 'public'),
    ],

    'owner' => [
        'enabled' => env('ENGAGEMENT_OWNER_ENABLED'),
        'include_global' => env('ENGAGEMENT_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('ENGAGEMENT_OWNER_AUTO_ASSIGN'),
    ],

    'reminder' => [
        'batch_size' => (int) env('ENGAGEMENT_REMINDER_BATCH_SIZE', 100),
        'claim_ttl' => (int) env('ENGAGEMENT_REMINDER_CLAIM_TTL', 300),
        'max_attempts' => (int) env('ENGAGEMENT_REMINDER_MAX_ATTEMPTS', 3),
        'default_channels' => ['mail', 'database'],
    ],

    'notifications' => [
        'reminder' => env('ENGAGEMENT_NOTIFICATION_REMINDER_CLASS', EngagementReminderNotification::class),
        'allowed' => [
            EngagementReminderNotification::class,
        ],
    ],

    'state' => [
        'result_limit' => (int) env('ENGAGEMENT_STATE_RESULT_LIMIT', 100),
    ],
];
