<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\Api\RoleRecord;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerContextTeamResolver;
use AIArmada\Membership\Actions\SyncMembershipRolesAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    request()->attributes->remove(OwnerContext::REQUEST_KEY);

    if (! Schema::hasTable((new AuthzScope)->getTable())) {
        Schema::create((new AuthzScope)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('scopeable_type');
            $table->uuid('scopeable_id');
            $table->string('label')->nullable();
            $table->timestamps();
            $table->unique(['scopeable_type', 'scopeable_id']);
        });
    }

    $this->service = app(SyncMembershipRolesAction::class);
    $this->subject = TestSubject::query()->create(['name' => 'Test Subject']);
    $this->user = User::query()->create([
        'name' => 'User',
        'email' => 'user@app.com',
        'password' => 'secret',
    ]);
});

it('ensures a role exists', function (): void {
    $role = $this->service->ensureExists(MemberRole::Admin);

    expect($role)->toBeInstanceOf(RoleRecord::class)
        ->name->toBe(MemberRole::Admin->spatieRoleName());
    expect($this->service->ensureExists(MemberRole::Admin)->id)->toBe($role->id);
});

it('builds canonical permission keys via PermissionKey for subject-scoped roles', function (): void {
    $captured = null;

    $api = Mockery::mock(RoleAdministrationApi::class);
    $api->shouldReceive('ensureRole')
        ->once()
        ->withArgs(function (string $name, string $guard, ?string $teamId, array $permissions, bool $prune) use (&$captured): bool {
            $captured = $permissions;

            return $name === MemberRole::Admin->spatieRoleName()
                && $guard === 'web'
                && $teamId === (string) $this->subject->getKey()
                && $prune === false;
        })
        ->andReturn(new RoleRecord(
            'role-id',
            MemberRole::Admin->spatieRoleName(),
            'web',
            (string) $this->subject->getKey(),
        ));

    $this->app->instance(RoleAdministrationApi::class, $api);
    $this->app->forgetInstance(SyncMembershipRolesAction::class);
    $service = app(SyncMembershipRolesAction::class);

    $service->ensureExists(
        MemberRole::Admin,
        teamId: (string) $this->subject->getKey(),
        subjectClass: TestSubject::class,
        guardName: 'web',
    );

    expect($captured)->toBe(['test-subject.update', 'test-subject.manageMembers']);
});

it('assigns role scoped to subject', function (): void {
    $this->service->assignToUser($this->subject, $this->user, MemberRole::Admin);

    setPermissionsTeamId($this->subject->getKey());
    expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeTrue();
    setPermissionsTeamId(null);
});

it('revokes role scoped to subject', function (): void {
    $this->service->assignToUser($this->subject, $this->user, MemberRole::Admin);
    $this->service->revokeFromUser($this->subject, $this->user, MemberRole::Admin);

    setPermissionsTeamId($this->subject->getKey());
    expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeFalse();
    setPermissionsTeamId(null);
});

it('restores the previous team after assignment fails', function (): void {
    setPermissionsTeamId('original-team');

    $api = Mockery::mock(RoleAdministrationApi::class);
    $api->shouldReceive('permissionNames')->zeroOrMoreTimes()->andReturn([]);
    $api->shouldReceive('ensureRole')->once()->andReturn(new RoleRecord(
        'role-id',
        MemberRole::Admin->spatieRoleName(),
        'web',
        (string) $this->subject->getKey(),
    ));
    $api->shouldReceive('assignRole')->once()->andReturnUsing(function (): never {
        expect(getPermissionsTeamId())->toBe($this->subject->getKey());

        throw new RuntimeException('Assignment failed');
    });

    $this->app->instance(RoleAdministrationApi::class, $api);
    $this->app->forgetInstance(SyncMembershipRolesAction::class);
    $this->service = app(SyncMembershipRolesAction::class);

    expect(fn () => $this->service->assignToUser(
        $this->subject,
        $this->user,
        MemberRole::Admin,
    ))->toThrow(RuntimeException::class, 'Assignment failed');

    expect(getPermissionsTeamId())->toBe('original-team');
});

it('restores the previous team after revocation fails', function (): void {
    setPermissionsTeamId('original-team');

    $api = Mockery::mock(RoleAdministrationApi::class);
    $api->shouldReceive('revokeRole')->once()->andReturnUsing(function (): never {
        expect(getPermissionsTeamId())->toBe($this->subject->getKey());

        throw new RuntimeException('Revocation failed');
    });

    $this->app->instance(RoleAdministrationApi::class, $api);
    $this->app->forgetInstance(SyncMembershipRolesAction::class);
    $this->service = app(SyncMembershipRolesAction::class);

    expect(fn () => $this->service->revokeFromUser(
        $this->subject,
        $this->user,
        MemberRole::Admin,
    ))->toThrow(RuntimeException::class, 'Revocation failed');

    expect(getPermissionsTeamId())->toBe('original-team');
});

it('requires a non-empty scalar subject key for team-scoped roles', function (): void {
    expect(fn () => $this->service->assignToUser(
        new TestSubject,
        $this->user,
        MemberRole::Admin,
    ))->toThrow(LogicException::class, 'A persisted membership subject is required.');
});

it('ensures global roles when Spatie teams are disabled', function (): void {
    app(PermissionRegistrar::class)->teams = false;
    config()->set('permission.teams', false);

    Schema::drop('roles');
    Schema::create('roles', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
        $table->unique(['name', 'guard_name']);
    });

    $role = $this->service->ensureExists(MemberRole::Admin);

    expect($role->name)->toBe(MemberRole::Admin->spatieRoleName())
        ->and(Schema::hasColumn('roles', 'team_id'))->toBeFalse();
});

it('clears and restores ambient team context for global role assignment', function (): void {
    config()->set('membership.features.team_scoped_roles', false);
    setPermissionsTeamId('ambient-team');

    $this->service->assignToUser($this->subject, $this->user, MemberRole::Admin);

    expect(getPermissionsTeamId())->toBe('ambient-team');

    setPermissionsTeamId(null);
    expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeTrue();
});

it('rejects a conflicting role mapping before writing any authz role', function (): void {
    config()->set('membership.role_mapping', ['viewer' => 'owner']);

    $api = Mockery::mock(RoleAdministrationApi::class);
    $api->shouldNotReceive('ensureRole');
    $api->shouldNotReceive('assignRole');
    $api->shouldNotReceive('permissionNames');

    $this->app->instance(RoleAdministrationApi::class, $api);
    $this->app->forgetInstance(SyncMembershipRolesAction::class);
    $service = app(SyncMembershipRolesAction::class);

    expect(fn () => $service->syncAll())
        ->toThrow(LogicException::class, 'Membership role mapping must be unique.')
        ->and(fn () => $service->assignToUser($this->subject, $this->user, MemberRole::Viewer))
        ->toThrow(LogicException::class, 'Membership role mapping must be unique.');
});

it('does not create missing managed scopes or revoke unrelated roles', function (bool $autoCreate): void {
    config()->set('authz.scopes.enabled', true);
    config()->set('authz.scopes.auto_create', true);
    config()->set('membership.features.team_scoped_roles', false);

    $this->service->assignToUser($this->subject, $this->user, MemberRole::Admin);

    config()->set('membership.features.team_scoped_roles', true);

    $other = TestSubject::query()->create(['name' => 'Other Subject']);
    $this->service->assignToUser($other, $this->user, MemberRole::Admin);
    $otherScope = AuthzScope::query()->whereMorphedTo('scopeable', $other)->sole();

    config()->set('authz.scopes.auto_create', $autoCreate);

    try {
        setPermissionsTeamId($otherScope->getKey());
        $this->service->revokeFromUser($this->subject, $this->user, MemberRole::Admin);

        expect(getPermissionsTeamId())->toBe($otherScope->getKey())
            ->and(AuthzScope::query()->whereMorphedTo('scopeable', $this->subject)->exists())->toBeFalse();

        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeTrue();

        setPermissionsTeamId(null);
        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeTrue();
    } finally {
        setPermissionsTeamId(null);
    }
})->with([true, false]);

it('assigns and revokes roles through the owner-context team resolver', function (): void {
    config()->set('permission.team_resolver', OwnerContextTeamResolver::class);
    app()->forgetInstance(PermissionRegistrar::class);
    app()->forgetInstance(SyncMembershipRolesAction::class);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    request()->attributes->remove(OwnerContext::REQUEST_KEY);

    $service = app(SyncMembershipRolesAction::class);
    $service->assignToUser($this->subject, $this->user, MemberRole::Admin);

    expect(OwnerContext::resolve())->toBeNull();

    OwnerContext::withOwner($this->subject, function (): void {
        expect(getPermissionsTeamId())->toBe((string) $this->subject->getKey());

        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeTrue();
    });

    $service->revokeFromUser($this->subject, $this->user, MemberRole::Admin);

    OwnerContext::withOwner($this->subject, function (): void {
        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeFalse();
    });

    expect(OwnerContext::resolve())->toBeNull();
});

it('uses the persisted managed scope identity for membership role assignments and revocations', function (): void {
    config()->set('authz.scopes.enabled', true);
    config()->set('authz.scopes.auto_create', true);

    $this->service->assignToUser($this->subject, $this->user, MemberRole::Admin);

    $scope = AuthzScope::query()
        ->where('scopeable_type', $this->subject->getMorphClass())
        ->where('scopeable_id', $this->subject->getKey())
        ->sole();

    expect($scope->getKey())->not->toBe($this->subject->getKey());

    try {
        setPermissionsTeamId($scope->getKey());
        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeTrue();

        $this->service->revokeFromUser($this->subject, $this->user, MemberRole::Admin);
        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeFalse();
    } finally {
        setPermissionsTeamId(null);
    }

    $this->service->assignToUser($this->subject, $this->user, MemberRole::Admin);
    $other = TestSubject::query()->create(['name' => 'Other Subject']);
    $this->service->assignToUser($other, $this->user, MemberRole::Viewer);
    $otherScope = AuthzScope::query()->whereMorphedTo('scopeable', $other)->sole();

    TestSubject::$vetoDeletion = true;

    try {
        expect($this->subject->delete())->toBeFalse()
            ->and(AuthzScope::query()->whereKey($scope->getKey())->exists())->toBeTrue();
    } finally {
        TestSubject::$vetoDeletion = false;
    }

    expect($this->subject->delete())->toBeTrue()
        ->and(AuthzScope::query()->whereKey($scope->getKey())->exists())->toBeFalse()
        ->and(AuthzScope::query()->whereKey($otherScope->getKey())->exists())->toBeTrue();

    try {
        setPermissionsTeamId($otherScope->getKey());
        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Viewer->spatieRoleName()))->toBeTrue();
    } finally {
        setPermissionsTeamId(null);
    }
});
