<?php

declare(strict_types=1);

return [
    'database' => [
        'table_prefix' => '',
        'tables' => [
            'links' => 'tracked_links',
            'clicks' => 'tracked_link_clicks',
        ],
    ],

    'defaults' => [
        'slug_length' => 7,
        'slug_alphabet' => 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789',
        'redirect_status' => 302,
    ],

    'owner' => [
        'enabled' => env('LINKS_OWNER_ENABLED'),
        'include_global' => env('LINKS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('LINKS_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'features' => [
        'tracking' => [
            'ip' => [
                'enabled' => true,
                'anonymize' => false,
            ],
            'user_agent' => [
                'enabled' => true,
                'store_raw' => true,
            ],
            'bots' => [
                'record' => true,
                'count' => false,
            ],
        ],
        'security' => [
            'require_https' => true,
            'allowed_hosts' => array_values(array_filter(
                array_map(
                    static fn (string $host): string => mb_strtolower(mb_trim($host)),
                    explode(',', (string) env('LINKS_ALLOWED_HOSTS', '')),
                ),
                static fn (string $host): bool => $host !== '',
            )),
            'reserved_slugs' => [
                'admin',
                'api',
                'app',
                'dashboard',
                'go',
                'links',
                'login',
                'logout',
                'register',
            ],
        ],
        'retention' => [
            'prune_clicks_after_days' => 365,
        ],
    ],

    'routing' => [
        'prefix' => 'go',
        'domain' => null,
        'middleware' => ['web'],
        'name' => 'links.redirect',
        'signature_ttl_minutes' => 60 * 24 * 30,
    ],
];
