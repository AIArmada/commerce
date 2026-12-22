<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Actions\AssignUserRole;
use AIArmada\Authz\Features\Authorization\Actions\EnsurePermissions;
use AIArmada\Authz\Features\Authorization\Actions\RevokeUserRole;
use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Support\UserWildcardPermissions;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Data\RecordReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Exceptions\RoleAlreadyExists;
use Spatie\Permission\Models\Permission as SpatiePermission;
use Spatie\Permission\PermissionRegistrar;

it('creates roles with existing permissions through the owning API', function (): void {
    $permission = Permission::create(['name' => 'role-definition.view', 'guard_name' => 'web']);

    $saved = app(RoleAdministrationApi::class)->saveRoleDefinition(null, 'definition-role', 'web', null, [$permission->name]);

    expect(Role::query()->findOrFail($saved->id)->permissions()->pluck('name')->all())->toBe([$permission->name]);
});

it('rolls back a role creation if the selected permissions do not exist', function (): void {
    expect(fn () => app(RoleAdministrationApi::class)->saveRoleDefinition(null, 'invalid-definition-role', 'web', null, ['missing.permission']))
        ->toThrow(PermissionDoesNotExist::class);

    expect(Role::query()->where('name', 'invalid-definition-role')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'missing.permission')->exists())->toBeFalse();
});

it('rolls back the role definition and existing permissions on an invalid edit', function (): void {
    $role = Role::create(['name' => 'atomic-definition-role', 'guard_name' => 'web']);
    $permission = Permission::findOrCreate('atomic-definition.view', 'web');
    $role->givePermissionTo($permission);

    expect(fn () => app(RoleAdministrationApi::class)->saveRoleDefinition((string) $role->getKey(), 'renamed-role', 'web', null, ['missing.permission']))
        ->toThrow(PermissionDoesNotExist::class);

    expect($role->fresh()->name)->toBe('atomic-definition-role')
        ->and($role->permissions()->pluck('name')->all())->toBe(['atomic-definition.view']);
});

it('removes role permission assignments when deleting a permission through the owning API', function (): void {
    $api = app(RoleAdministrationApi::class);
    $id = $api->savePermissionDefinition(null, 'definition.delete', 'web');
    $role = $api->saveRoleDefinition(null, 'definition-delete-role', 'web', null, ['definition.delete']);

    expect($api->deletePermissionDefinition($id))->toBeTrue()
        ->and(Permission::query()->find($id))->toBeNull()
        ->and(Role::query()->findOrFail($role->id)->permissions()->count())->toBe(0);
});

it('trims whitespace from role and permission names', function (): void {
    $api = app(RoleAdministrationApi::class);

    $permissionId = $api->savePermissionDefinition(null, '  trimmed.permission  ', 'web');
    $role = $api->saveRoleDefinition(null, '  trimmed-role  ', 'web', null, ['trimmed.permission']);

    expect(Permission::query()->findOrFail($permissionId)->name)->toBe('trimmed.permission')
        ->and(Role::query()->findOrFail($role->id)->name)->toBe('trimmed-role');
});

it('rejects a non-uuid role scope when authz scopes are enabled', function (): void {
    $registrar = app(PermissionRegistrar::class);
    $previousTeams = $registrar->teams;
    $registrar->teams = true;
    config()->set('authz.scopes.enabled', true);

    try {
        expect(fn () => app(RoleAdministrationApi::class)->saveRoleDefinition(null, 'scoped-role', 'web', 'not-a-uuid', []))
            ->toThrow(AuthorizationException::class);
    } finally {
        $registrar->teams = $previousTeams;
        config()->set('authz.scopes.enabled', false);
    }
});

it('returns false when assigning a missing role or a missing user record', function (): void {
    $api = app(RoleAdministrationApi::class);
    $user = User::factory()->create();
    $record = new RecordReference($user->getMorphClass(), (string) $user->getKey());

    expect($api->assignExistingRole($record, 'missing-role', 'web', null))->toBeFalse();

    Role::findOrCreate('assignable-role', 'web');
    $ghost = new RecordReference(User::class, (string) Str::uuid());

    expect($api->assignExistingRole($ghost, 'assignable-role', 'web', null))->toBeFalse();
});

it('throws when syncing roles or permissions for a missing user', function (): void {
    $api = app(RoleAdministrationApi::class);
    $ghost = new RecordReference(User::class, (string) Str::uuid());

    expect(fn () => $api->syncUserRoles($ghost, [], 'web', false, 'all', null, true))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $api->syncUserPermissions($ghost, [], 'web'))
        ->toThrow(AuthorizationException::class);
});

it('detaches multiple roles in a single sync', function (): void {
    $user = User::factory()->create();
    $user->assignRole(
        Role::findOrCreate('sync-role-one', 'web'),
        Role::findOrCreate('sync-role-two', 'web'),
    );

    expect($user->roles()->count())->toBe(2);

    $api = app(RoleAdministrationApi::class);
    $api->syncUserRoles(new RecordReference($user->getMorphClass(), (string) $user->getKey()), [], 'web', false, 'all', null, true);

    expect($user->fresh()->roles()->count())->toBe(0);
});

it('bulk creates permissions without duplicates', function (): void {
    app(EnsurePermissions::class)->execute('web', ['bulk.permission.one', 'bulk.permission.two', 'bulk.permission.one']);

    expect(Permission::query()->whereIn('name', ['bulk.permission.one', 'bulk.permission.two'])->count())->toBe(2);
});

it('assigns and revokes roles through the administration api', function (): void {
    $user = User::factory()->create();
    $role = Role::findOrCreate('api-assignable-role', 'web');
    $api = app(RoleAdministrationApi::class);
    $record = new RecordReference($user->getMorphClass(), (string) $user->getKey());

    $api->assignRole($record, (string) $role->getKey());

    expect($user->fresh()->hasRole('api-assignable-role'))->toBeTrue();

    $api->revokeRole($record, 'api-assignable-role');

    expect($user->fresh()->hasRole('api-assignable-role'))->toBeFalse();
});

it('rejects existing role assignments for a guard unsupported by the target model', function (): void {
    $user = User::factory()->create();
    $record = new RecordReference($user->getMorphClass(), (string) $user->getKey());
    $role = Role::findOrCreate('unsupported-guard-role', 'unsupported-guard');
    $api = app(RoleAdministrationApi::class);

    expect($api->assignExistingRole($record, $role->name, 'unsupported-guard', null))->toBeFalse()
        ->and($user->roles()->whereKey($role->getKey())->exists())->toBeFalse();
});

it('assigns an existing role for a supported guard idempotently', function (): void {
    $user = User::factory()->create();
    $record = new RecordReference($user->getMorphClass(), (string) $user->getKey());
    config()->set('auth.guards.web.provider', 'users');
    config()->set('auth.providers.users.model', User::class);
    $role = Role::query()->create(['name' => 'existing-valid-role', 'guard_name' => 'web', 'team_id' => null]);
    $api = app(RoleAdministrationApi::class);

    expect($api->assignExistingRole($record, $role->name, 'web', null))->toBeTrue()
        ->and($api->assignExistingRole($record, $role->name, 'web', null))->toBeTrue()
        ->and(DB::table('model_has_roles')->where('role_id', $role->getKey())->where('model_type', $user->getMorphClass())->where('model_id', $user->getKey())->whereNull('team_id')->count())->toBe(1);
});

it('rejects malformed authorization scope and subject identifiers before role assignment', function (): void {
    $user = User::factory()->create();
    $role = Role::query()->create(['name' => 'malformed-scope-role', 'guard_name' => 'web', 'team_id' => null]);
    $api = app(RoleAdministrationApi::class);

    expect($api->assignExistingRole(new RecordReference(User::class, (string) $user->getKey()), $role->name, 'web', 'not-a-uuid'))->toBeFalse()
        ->and($api->assignExistingRole(new RecordReference(User::class, 'not-a-uuid'), $role->name, 'web', null))->toBeFalse()
        ->and(DB::table('model_has_roles')->where('role_id', $role->getKey())->count())->toBe(0);
});

it('rejects vetoed role and permission creation through the model and owning API', function (): void {
    Role::creating(static fn (): bool => false);
    Permission::creating(static fn (): bool => false);

    try {
        expect(fn () => Role::create(['name' => 'vetoed-role', 'guard_name' => 'web']))
            ->toThrow(RuntimeException::class, 'Authorization definition creation was rejected.')
            ->and(fn () => Permission::create(['name' => 'vetoed.permission', 'guard_name' => 'web']))
            ->toThrow(RuntimeException::class, 'Authorization definition creation was rejected.')
            ->and(fn () => app(RoleAdministrationApi::class)->ensureRole('vetoed-role', 'web', null, [], false))
            ->toThrow(RuntimeException::class, 'Authorization definition creation was rejected.');

        expect(Role::query()->where('name', 'vetoed-role')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'vetoed.permission')->exists())->toBeFalse();
    } finally {
        Role::flushEventListeners();
        Permission::flushEventListeners();
        Role::clearBootedModels();
    }
});

it('rejects assignment of a role belonging to another team', function (): void {
    $user = User::factory()->create();
    $role = Role::query()->create(['name' => 'foreign-team-role', 'guard_name' => 'web', 'team_id' => (string) Str::uuid()]);
    $previous = getPermissionsTeamId();
    setPermissionsTeamId((string) Str::uuid());

    try {
        expect(fn () => app(RoleAdministrationApi::class)->assignRole(new RecordReference($user->getMorphClass(), (string) $user->getKey()), (string) $role->getKey()))
            ->toThrow(AuthorizationException::class, 'The selected role does not belong to the current team.');

        expect(DB::table('model_has_roles')->where('role_id', $role->getKey())->exists())->toBeFalse();
    } finally {
        setPermissionsTeamId($previous);
    }
});

it('normalizes equivalent uuid selections without duplicating role or permission assignments', function (): void {
    $user = User::factory()->create();
    $role = Role::query()->create(['name' => 'uuid-selection-role', 'guard_name' => 'web', 'team_id' => null]);
    $permission = Permission::create(['name' => 'uuid-selection.permission', 'guard_name' => 'web']);
    $api = app(RoleAdministrationApi::class);
    $record = new RecordReference($user->getMorphClass(), (string) $user->getKey());

    $previous = getPermissionsTeamId();
    setPermissionsTeamId(null);

    try {
        $api->syncUserRoles($record, [$role->id, mb_strtoupper($role->id)], 'web', false, 'all', null, true);
        $api->syncUserPermissions($record, [$permission->id, mb_strtoupper($permission->id)], 'web');
        $api->syncUserRoles($record, [mb_strtoupper($role->id)], 'web', false, 'all', null, true);
        $api->syncUserPermissions($record, [mb_strtoupper($permission->id)], 'web');

        expect(DB::table('model_has_roles')->where('model_id', $user->id)->where('model_type', $user->getMorphClass())->where('role_id', $role->id)->whereNull('team_id')->count())->toBe(1)
            ->and(DB::table('model_has_permissions')->where('model_id', $user->id)->where('model_type', $user->getMorphClass())->where('permission_id', $permission->id)->whereNull('team_id')->count())->toBe(1);
    } finally {
        setPermissionsTeamId($previous);
    }
});

it('refuses role mutations on a different database connection', function (): void {
    $user = User::factory()->create();
    $role = Role::findOrCreate('connection-bound-role', 'web');
    config()->set('database.connections.authz_other', config('database.connections.' . config('database.default')));
    $user->setConnection('authz_other');

    expect(fn () => app(AssignUserRole::class)->execute($user, (string) $role->getKey()))
        ->toThrow(AuthorizationException::class, 'Authorization mutations require a shared database connection.')
        ->and(fn () => app(RevokeUserRole::class)->execute($user, 'connection-bound-role'))
        ->toThrow(AuthorizationException::class, 'Authorization mutations require a shared database connection.');

    expect(DB::table('model_has_roles')->where('role_id', $role->getKey())->exists())->toBeFalse();
});

it('atomically ensures requested permissions on create and edit and flushes caches', function (): void {
    $api = app(RoleAdministrationApi::class);
    $user = User::factory()->create();

    $created = $api->saveRoleDefinition(
        null,
        'atomic-ensure-role',
        'web',
        null,
        ['atomic.ensure.view'],
        ['atomic.ensure.view', 'atomic.ensure.unused'],
    );

    expect(Permission::query()->where('name', 'atomic.ensure.view')->where('guard_name', 'web')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'atomic.ensure.unused')->exists())->toBeFalse()
        ->and(Role::query()->findOrFail($created->id)->permissions()->pluck('name')->all())->toBe(['atomic.ensure.view']);

    $user->assignRole(Role::query()->findOrFail($created->id));
    UserWildcardPermissions::for($user);
    expect(UserWildcardPermissions::hasCachedEntries())->toBeTrue()
        ->and($user->can('atomic.ensure.view'))->toBeTrue()
        ->and($user->can('atomic.ensure.update'))->toBeFalse();

    $updated = $api->saveRoleDefinition(
        $created->id,
        'atomic-ensure-role',
        'web',
        null,
        ['atomic.ensure.view', 'atomic.ensure.update'],
        ['atomic.ensure.update'],
    );

    expect(UserWildcardPermissions::hasCachedEntries())->toBeFalse()
        ->and(Permission::query()->where('name', 'atomic.ensure.update')->where('guard_name', 'web')->exists())->toBeTrue()
        ->and(Role::query()->findOrFail($updated->id)->permissions()->orderBy('name')->pluck('name')->all())->toBe(['atomic.ensure.update', 'atomic.ensure.view'])
        ->and($user->can('atomic.ensure.update'))->toBeTrue();
});

it('rolls back ensured permissions when a non-ensured permission is missing', function (): void {
    $api = app(RoleAdministrationApi::class);

    expect(fn () => $api->saveRoleDefinition(
        null,
        'partial-missing-role',
        'web',
        null,
        ['ensured.will.rollback', 'missing.non.ensured'],
        ['ensured.will.rollback'],
    ))->toThrow(PermissionDoesNotExist::class);

    expect(Role::query()->where('name', 'partial-missing-role')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'ensured.will.rollback')->exists())->toBeFalse();
});

it('creates zero permissions when role save fails due to duplicate name, assigned role guard or scope change, missing scope, or vetoed creating event', function (): void {
    $api = app(RoleAdministrationApi::class);
    config()->set('authz.guards', ['web', 'api']);

    Role::query()->create(['name' => 'duplicate-guard-role', 'guard_name' => 'web', 'team_id' => null]);

    expect(fn () => $api->saveRoleDefinition(null, 'duplicate-guard-role', 'web', null, ['dup.perm'], ['dup.perm']))
        ->toThrow(RoleAlreadyExists::class);
    expect(Permission::query()->where('name', 'dup.perm')->exists())->toBeFalse();

    $assignedRole = Role::query()->create(['name' => 'assigned-immutable-role', 'guard_name' => 'web', 'team_id' => null]);
    $user = User::factory()->create();
    $user->assignRole($assignedRole);

    expect(fn () => $api->saveRoleDefinition((string) $assignedRole->getKey(), 'assigned-immutable-role', 'api', null, ['guard-change.perm'], ['guard-change.perm']))
        ->toThrow(AuthorizationException::class, 'An assigned role cannot change its guard or scope.');
    expect(Permission::query()->where('name', 'guard-change.perm')->exists())->toBeFalse();

    $registrar = app(PermissionRegistrar::class);
    $previousTeams = $registrar->teams;
    $registrar->teams = true;
    config()->set('authz.scopes.enabled', true);

    try {
        $newScope = AuthzScope::query()->create([
            'scopeable_type' => User::class,
            'scopeable_id' => $user->getKey(),
            'label' => 'Immutable Scope Check',
        ]);

        expect(fn () => $api->saveRoleDefinition((string) $assignedRole->getKey(), 'assigned-immutable-role', 'web', (string) $newScope->getKey(), ['scope-change.perm'], ['scope-change.perm']))
            ->toThrow(AuthorizationException::class, 'An assigned role cannot change its guard or scope.');
        expect(Permission::query()->where('name', 'scope-change.perm')->exists())->toBeFalse();

        expect(fn () => $api->saveRoleDefinition(null, 'missing-scope-role', 'web', (string) Str::uuid(), ['missing-scope.perm'], ['missing-scope.perm']))
            ->toThrow(AuthorizationException::class, 'The selected authorization scope does not exist.');
        expect(Permission::query()->where('name', 'missing-scope.perm')->exists())->toBeFalse();

        expect(fn () => $api->saveRoleDefinition(null, 'invalid-scope-role', 'web', 'not-a-uuid', ['bad-scope.perm'], ['bad-scope.perm']))
            ->toThrow(AuthorizationException::class, 'Invalid role scope identifier.');
        expect(Permission::query()->where('name', 'bad-scope.perm')->exists())->toBeFalse();
    } finally {
        $registrar->teams = $previousTeams;
        config()->set('authz.scopes.enabled', false);
    }

    Role::creating(static fn (): bool => false);

    try {
        expect(fn () => $api->saveRoleDefinition(null, 'vetoed-ensure-role', 'web', null, ['vetoed.ensure.perm'], ['vetoed.ensure.perm']))
            ->toThrow(RuntimeException::class, 'Authorization definition save was rejected.');
        expect(Role::query()->where('name', 'vetoed-ensure-role')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'vetoed.ensure.perm')->exists())->toBeFalse();
    } finally {
        Role::flushEventListeners();
        Role::clearBootedModels();
    }
});

it('rejects invalid ensure permission names', function (string $invalidName): void {
    expect(fn () => app(RoleAdministrationApi::class)->saveRoleDefinition(
        null,
        'invalid-ensure-name-role',
        'web',
        null,
        [$invalidName],
        [$invalidName],
    ))->toThrow(InvalidArgumentException::class, 'A valid permission name is required.');

    expect(Role::query()->where('name', 'invalid-ensure-name-role')->exists())->toBeFalse();
})->with([
    'empty' => [''],
    'leading space' => [' leading.space'],
    'trailing space' => ['trailing.space '],
    'too long' => [str_repeat('a', 256)],
]);

it('rejects ensuring permissions when the permission model uses a different database connection', function (): void {
    config()->set('database.connections.authz_perm_other', config('database.connections.' . config('database.default')));
    config()->set('permission.models.permission', RoleDefinitionOtherConnectionPermission::class);
    $registrar = app(PermissionRegistrar::class);
    $previousPermissionClass = $registrar->getPermissionClass();
    $registrar->setPermissionClass(RoleDefinitionOtherConnectionPermission::class);

    try {
        expect(fn () => app(RoleAdministrationApi::class)->saveRoleDefinition(
            null,
            'cross-connection-ensure-role',
            'web',
            null,
            ['cross.conn.perm'],
            ['cross.conn.perm'],
        ))->toThrow(AuthorizationException::class, 'Authorization mutations require a shared database connection.');

        expect(Role::query()->where('name', 'cross-connection-ensure-role')->exists())->toBeFalse();
    } finally {
        $registrar->setPermissionClass($previousPermissionClass);
    }
});

final class RoleDefinitionOtherConnectionPermission extends SpatiePermission
{
    protected $connection = 'authz_perm_other';
}
