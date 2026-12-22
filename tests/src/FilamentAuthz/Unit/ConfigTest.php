<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\FilamentAuthz\Http\Middleware\AuthenticateImpersonation;

describe('config', function (): void {
    it('loads core authorization and Filament navigation configuration', function (): void {
        expect(config('authz.guards'))->toBeArray()->toContain('web')
            ->and(config('filament-authz'))->not->toHaveKey('guards')
            ->and(config('authz.super_admin_role'))->toBeString()->not->toBeEmpty()
            ->and(config('authz.wildcard_permissions'))->toBeBool()
            ->and(config('filament-authz.navigation.group'))->toBeString()
            ->and(config('filament-authz.navigation.sort'))->toBeInt()
            ->and(config('authz.sync'))->toBeArray()
            ->and(config('authz.sync.permissions'))->toBeArray()
            ->and(config('authz.sync.roles'))->toBeArray();
    });

    it('configures UUID permission models and authz table names', function (): void {
        expect(config('permission.models.permission'))->toBe(Permission::class)
            ->and(config('permission.models.role'))->toBe(Role::class)
            ->and(config('permission.table_names.roles'))->toBe(AIArmada\Authz\authz_table('roles'))
            ->and(config('permission.table_names.permissions'))->toBe(AIArmada\Authz\authz_table('permissions'));
    });

    it('resolves the Authz scope table from core config', function (): void {
        config()->set('authz.database.table_prefix', 'tenant_');
        config()->set('authz.database.tables.scopes', 'scopes');

        expect((new AuthzScope)->getTable())->toBe('tenant_scopes');
    });

    it('defaults impersonation middleware to web and AuthenticateImpersonation', function (): void {
        expect(config('filament-authz.impersonate.middleware'))->toBe([
            'web',
            AuthenticateImpersonation::class,
        ]);
    });
});
