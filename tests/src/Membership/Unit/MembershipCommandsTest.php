<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\SyncMembershipRolesAction;
use AIArmada\Membership\EntryPoints\Commands\SyncRolesCommand;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\MembershipServiceProvider;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Support\Facades\Artisan;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    app()->register(MembershipServiceProvider::class);
});

it('syncs all membership roles via service', function (): void {
    $service = app(SyncMembershipRolesAction::class);

    foreach (MemberRole::cases() as $role) {
        expect(Role::where('name', $role->spatieRoleName())->exists())->toBeFalse();
    }

    $count = $service->syncAll();

    expect($count)->toBe(count(MemberRole::cases()));

    foreach (MemberRole::cases() as $role) {
        expect(Role::where('name', $role->spatieRoleName())->exists())->toBeTrue();
    }
});

it('reconciles permissions additively unless pruning is requested', function (): void {
    $service = app(SyncMembershipRolesAction::class);
    $record = $service->ensureExists(MemberRole::Admin);
    $role = Role::query()->findOrFail($record->id);
    $externalPermission = Permission::findOrCreate('membership.external', 'web');

    $role->givePermissionTo($externalPermission);

    Artisan::call('membership:sync-roles');

    expect($role->fresh()->permissions->pluck('name')->all())
        ->toContain('membership.external');

    Artisan::call('membership:sync-roles', ['--prune' => true]);

    expect($role->fresh()->permissions->pluck('name')->all())
        ->not->toContain('membership.external');
});

it('preserves subject-prefixed permissions when pruning shared roles', function (): void {
    config()->set('membership.features.team_scoped_roles', false);
    $subject = TestSubject::query()->create(['name' => 'Prune Subject']);
    $user = User::query()->create([
        'name' => 'Prune Member',
        'email' => 'prune-member@example.com',
        'password' => 'secret',
    ]);

    AddMemberAction::make()->handle($subject, $user, MemberRole::Admin);

    $role = Role::query()->where('name', MemberRole::Admin->spatieRoleName())->firstOrFail();

    expect($role->permissions->pluck('name')->all())
        ->toContain('test-subject.update', 'test-subject.manageMembers');

    Artisan::call('membership:sync-roles', ['--prune' => true]);

    $permissionNames = $role->fresh()->permissions->pluck('name')->all();

    expect($permissionNames)
        ->toContain('test-subject.update', 'test-subject.manageMembers')
        ->not->toContain('update');
});

it('registers the canonical role reconciliation command without a host pivot generator', function (): void {
    $commands = Artisan::all();

    expect($commands['membership:sync-roles'])->toBeInstanceOf(SyncRolesCommand::class)
        ->and($commands)->not->toHaveKey('membership:make-pivot');
});
