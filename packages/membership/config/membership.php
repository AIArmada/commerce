<?php

declare(strict_types=1);

use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;

return [
    'database' => [
        'tables' => [
            'applications' => env('MEMBERSHIP_TABLE_APPLICATIONS', 'membership_applications'),
            'invitations' => env('MEMBERSHIP_TABLE_INVITATIONS', 'membership_invitations'),
        ],
    ],

    'models' => [
        'application' => MembershipApplication::class,
        'invitation' => MembershipInvitation::class,
    ],

    'invitations' => [
        'token_length' => 64,
        'default_expiry_days' => 14,
        'default_channel' => 'email',
        'channels' => [],
        'verifiers' => [],
    ],

    'pivot' => [
        'table_suffix' => env('MEMBERSHIP_PIVOT_SUFFIX', '_members'),
    ],

    'role_mapping' => [
        'owner' => env('MEMBERSHIP_ROLE_OWNER_NAME', 'owner'),
        'admin' => env('MEMBERSHIP_ROLE_ADMIN_NAME', 'admin'),
        'editor' => env('MEMBERSHIP_ROLE_EDITOR_NAME', 'editor'),
        'viewer' => env('MEMBERSHIP_ROLE_VIEWER_NAME', 'viewer'),
    ],

    'role_permissions' => [
        'owner' => ['*'],
        'admin' => ['update', 'manage-members'],
        'editor' => ['update'],
        'viewer' => ['view'],
    ],

    'owner' => [
        'enabled' => env('MEMBERSHIP_OWNER_ENABLED'),
        'include_global' => env('MEMBERSHIP_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('MEMBERSHIP_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'features' => [
        'team_scoped_roles' => env('MEMBERSHIP_TEAM_SCOPED', true),
    ],
];
