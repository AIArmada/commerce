<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Actions\ManageGlobalRoleLifecycleAction;
use AIArmada\Authz\Features\Authorization\Actions\ManageScopedRoleLifecycleAction;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Queries\ScopedRoleCatalog;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Data\RecordReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

it('preserves global assignments and restores scoped role and permission assignments idempotently', function (): void {
    config()->set('authz.scopes.enabled', true);
    $actor = User::factory()->create();
    $subject = User::factory()->create();
    $scope = AuthzScope::query()->create([
        'scopeable_type' => $subject->getMorphClass(),
        'scopeable_id' => $subject->getKey(),
    ]);

    setPermissionsTeamId(null);
    $global = Role::create(['name' => 'global-lifecycle', 'guard_name' => 'web']);
    $actor->assignRole($global);

    setPermissionsTeamId($scope->getKey());
    $role = Role::create(['name' => 'scoped-lifecycle', 'guard_name' => 'web', 'team_id' => $scope->getKey()]);
    $permission = Permission::findOrCreate('lifecycle.read', 'web');
    $actor->assignRole($role);
    $actor->givePermissionTo($permission);
    setPermissionsTeamId(null);

    $record = new RecordReference($actor->getMorphClass(), (string) $actor->getKey());
    $action = app(ManageScopedRoleLifecycleAction::class);
    $snapshot = $action->snapshot($record);

    expect($snapshot['scoped_roles'])->toHaveCount(1)
        ->and($snapshot['scoped_permissions'])->toHaveCount(1);

    $action->detach($record);

    expect($action->snapshot($record))->toBe(['scoped_roles' => [], 'scoped_permissions' => []])
        ->and(DB::table('model_has_roles')->where('role_id', $global->getKey())->exists())->toBeTrue();

    $action->restore($record, $snapshot);
    $action->restore($record, $snapshot);

    expect($action->snapshot($record))->toBe($snapshot)
        ->and(app(ScopedRoleCatalog::class)->roleNamesFor($record, new RecordReference($subject->getMorphClass(), (string) $subject->getKey())))->toBe(['scoped-lifecycle']);

    $invalid = $snapshot;
    $invalid['scoped_roles'][0]['model_id'] = (string) $subject->getKey();

    expect(fn () => $action->restore($record, $invalid))->toThrow(AuthorizationException::class)
        ->and($action->snapshot($record))->toBe($snapshot);
});

it('restores global assignments without modifying scoped assignments or accepting foreign identities', function (): void {
    config()->set('authz.scopes.enabled', true);
    $actor = User::factory()->create();
    $subject = User::factory()->create();
    $scope = AuthzScope::query()->create([
        'scopeable_type' => $subject->getMorphClass(),
        'scopeable_id' => $subject->getKey(),
    ]);

    setPermissionsTeamId(null);
    $global = Role::create(['name' => 'global-restore', 'guard_name' => 'web']);
    $permission = Permission::findOrCreate('global.restore', 'web');
    $actor->assignRole($global);
    $actor->givePermissionTo($permission);

    setPermissionsTeamId($scope->getKey());
    $scoped = Role::create(['name' => 'scope-restore', 'guard_name' => 'web', 'team_id' => $scope->getKey()]);
    $actor->assignRole($scoped);
    setPermissionsTeamId(null);

    $record = new RecordReference($actor->getMorphClass(), (string) $actor->getKey());
    $action = app(ManageGlobalRoleLifecycleAction::class);
    $snapshot = $action->snapshot($record);

    expect($snapshot['model_has_roles'])->toHaveCount(1)
        ->and($snapshot['model_has_permissions'])->toHaveCount(1);

    $action->detach($record);
    expect($action->snapshot($record))->toBe(['model_has_roles' => [], 'model_has_permissions' => []])
        ->and(DB::table('model_has_roles')->where('role_id', $scoped->getKey())->exists())->toBeTrue();

    $action->restore($record, $snapshot);
    $action->restore($record, $snapshot);
    expect($action->snapshot($record))->toBe($snapshot);

    $invalid = $snapshot;
    $invalid['model_has_roles'][0]['model_id'] = (string) $subject->getKey();

    expect(fn () => $action->restore($record, $invalid))->toThrow(AuthorizationException::class)
        ->and($action->snapshot($record))->toBe($snapshot);
});
