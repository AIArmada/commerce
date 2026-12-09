<?php

declare(strict_types=1);

return [
    'super_admin_role' => env('AUTHZ_SUPER_ADMIN_ROLE', 'super_admin'),
    'guards' => ['web'],
    'users' => [
        'email_column' => 'email',
        'name_column' => 'name',
    ],
    'wildcard_permissions' => env('AUTHZ_WILDCARD_PERMISSIONS', true),
    'permissions' => [
        'separator' => env('AUTHZ_PERMISSION_SEPARATOR', '.'),
        'case' => env('AUTHZ_PERMISSION_CASE', 'camel'),
    ],
    'custom_permissions' => [],
    'sync' => [
        'permissions' => [],
        'roles' => [],
    ],
    'scopes' => [
        'enabled' => false,
        'auto_create' => true,
        'enforce' => true,
    ],
    'impersonate' => [
        'guard' => env('AUTHZ_IMPERSONATE_GUARD', 'web'),
    ],
];
