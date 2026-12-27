<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\Api\RoleRecord;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ChangeMemberRoleAction;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Membership\Actions\SyncMembershipRolesAction;
use AIArmada\Membership\Actions\TransferOwnershipAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    $this->subject = TestSubject::query()->create(['name' => 'Test Subject']);
    $this->user = User::query()->create([
        'name' => 'User',
        'email' => 'user@app.com',
        'password' => 'secret',
    ]);
});

it('adds a member to the subject', function (): void {
    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );

    expect(Role::where('name', MemberRole::Admin->spatieRoleName())->exists())->toBeTrue();

    $this->subject->load('members');
    expect($this->subject->members)->toHaveCount(1);
});

it('does not duplicate members', function (): void {
    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );

    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );

    $this->subject->load('members');
    expect($this->subject->members)->toHaveCount(1);
});

it('sets the role on the pivot', function (): void {
    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Editor,
    );

    $pivot = $this->subject->members()->first()?->pivot;
    expect($pivot)->not->toBeNull()
        ->role->toBe(MemberRole::Editor->spatieRoleName())
        ->joined_at->not->toBeNull();
});

it('removes a member from the subject', function (): void {
    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );

    RemoveMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
    );

    $this->subject->load('members');
    expect($this->subject->members)->toHaveCount(0);

    setPermissionsTeamId($this->subject->getKey());
    $this->user->unsetRelation('roles');
    expect($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeFalse();
    setPermissionsTeamId(null);
});

it('is idempotent when removing non-member', function (): void {
    RemoveMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
    );

    $this->subject->load('members');
    expect($this->subject->members)->toHaveCount(0);
});

it('changes the role of a member', function (): void {
    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Viewer,
    );

    ChangeMemberRoleAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );

    $pivot = $this->subject->members()->first()?->pivot;
    expect($pivot)->not->toBeNull()
        ->role->toBe(MemberRole::Admin->spatieRoleName());

    setPermissionsTeamId($this->subject->getKey());
    $this->user->unsetRelation('roles');
    expect($this->user->hasRole(MemberRole::Viewer->spatieRoleName()))->toBeFalse()
        ->and($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeTrue();
    setPermissionsTeamId(null);
});

it('preserves unrelated roles and memberships in other subjects', function (): void {
    $subject2 = TestSubject::query()->create(['name' => 'Test Subject 2']);

    setPermissionsTeamId($this->subject->getKey());
    $externalRole = Role::findOrCreate('external-auditor', 'web');
    $this->user->assignRole($externalRole);
    setPermissionsTeamId(null);

    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Viewer,
    );
    AddMemberAction::make()->handle(
        subject: $subject2,
        user: $this->user,
        role: MemberRole::Viewer,
    );

    ChangeMemberRoleAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );
    RemoveMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
    );

    setPermissionsTeamId($this->subject->getKey());
    $this->user->unsetRelation('roles');
    expect($this->user->hasRole('external-auditor'))->toBeTrue()
        ->and($this->user->hasRole(MemberRole::Admin->spatieRoleName()))->toBeFalse()
        ->and($this->user->hasRole(MemberRole::Viewer->spatieRoleName()))->toBeFalse();

    setPermissionsTeamId($subject2->getKey());
    $this->user->unsetRelation('roles');
    expect($this->user->hasRole(MemberRole::Viewer->spatieRoleName()))->toBeTrue();

    setPermissionsTeamId(null);
});

it('rejects changing the role of a non-member', function (): void {
    expect(fn () => ChangeMemberRoleAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    ))->toThrow(RuntimeException::class, 'Cannot change the role of a non-member.');
});

it('preserves existing members when adding new ones', function (): void {
    $user2 = User::query()->create([
        'name' => 'User 2',
        'email' => 'user2@app.com',
        'password' => 'secret',
    ]);

    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );

    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $user2,
        role: MemberRole::Viewer,
    );

    $this->subject->load('members');
    expect($this->subject->members)->toHaveCount(2);
});

it('rejects a different model with the same key as a member', function (): void {
    AddMemberAction::make()->handle($this->subject, $this->user, MemberRole::Viewer);

    $impostor = new TestSubject;
    $impostor->setAttribute($impostor->getKeyName(), $this->user->getKey());
    $impostor->exists = true;

    expect(fn () => AddMemberAction::make()->handle($this->subject, $impostor, MemberRole::Admin))
        ->toThrow(InvalidArgumentException::class, 'The member must be a persisted instance of the membership user model.')
        ->and(fn () => ChangeMemberRoleAction::make()->handle($this->subject, $impostor, MemberRole::Admin))
        ->toThrow(InvalidArgumentException::class, 'The member must be a persisted instance of the membership user model.')
        ->and(fn () => RemoveMemberAction::make()->handle($this->subject, $impostor))
        ->toThrow(InvalidArgumentException::class, 'The member must be a persisted instance of the membership user model.');

    expect($this->subject->members()->first()?->pivot->role)->toBe(MemberRole::Viewer->spatieRoleName());
});

it('does not resurrect a removed membership when changing its role', function (): void {
    AddMemberAction::make()->handle($this->subject, $this->user, MemberRole::Viewer);

    $staleMember = $this->subject->members()->firstOrFail();
    RemoveMemberAction::make()->handle($this->subject, $this->user);

    expect(fn () => ChangeMemberRoleAction::make()->handle($this->subject, $staleMember, MemberRole::Admin))
        ->toThrow(RuntimeException::class, 'Cannot change the role of a non-member.');

    expect($this->subject->members()->count())->toBe(0);
});

it('refuses to silently downgrade an existing member through add-member', function (): void {
    AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Admin,
    );

    expect(fn () => AddMemberAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        role: MemberRole::Viewer,
    ))->toThrow(InvalidArgumentException::class, 'Existing members keep their current role');

    $pivot = $this->subject->members()->first()?->pivot;

    expect($pivot)->not->toBeNull()
        ->role->toBe(MemberRole::Admin->spatieRoleName());
});

it('rejects an unsaved subject with an existing subject key', function (): void {
    $subject = new TestSubject;
    $subject->setAttribute($subject->getKeyName(), $this->subject->getKey());

    expect(fn () => AddMemberAction::make()->handle($subject, $this->user, MemberRole::Viewer))
        ->toThrow(InvalidArgumentException::class, 'A persisted membership subject is required.')
        ->and($this->subject->members()->count())->toBe(0);
});

it('rejects a member from another database connection before mutating memberships', function (): void {
    config()->set('database.connections.membership_other', config('database.connections.' . config('database.default')));
    $user = clone $this->user;
    $user->setConnection('membership_other');

    expect(fn () => AddMemberAction::make()->handle($this->subject, $user, MemberRole::Viewer))
        ->toThrow(InvalidArgumentException::class, 'Membership writes require the member and subject to share a database connection.')
        ->and($this->subject->members()->count())->toBe(0);
});

it('does not grant authorization roles when a custom pivot vetoes membership writes', function (): void {
    $subject = VetoedMembershipPivotSubject::query()->findOrFail($this->subject->getKey());

    expect(fn () => AddMemberAction::make()->handle($subject, $this->user, MemberRole::Viewer))
        ->toThrow(RuntimeException::class, 'Membership persistence was cancelled.');

    expect($subject->members()->count())->toBe(0)
        ->and(Role::query()->where('name', MemberRole::Viewer->spatieRoleName())->exists())->toBeFalse();

    AddMemberAction::make()->handle($this->subject, $this->user, MemberRole::Viewer);

    expect(fn () => ChangeMemberRoleAction::make()->handle($subject, $this->user, MemberRole::Admin))
        ->toThrow(RuntimeException::class, 'Membership persistence was cancelled.');

    expect($subject->members()->firstOrFail()->pivot->role)->toBe(MemberRole::Viewer->spatieRoleName())
        ->and(Role::query()->where('name', MemberRole::Admin->spatieRoleName())->exists())->toBeFalse();
});

it('rejects ownership transfers when a custom pivot vetoes the demotion', function (): void {
    $subject = VetoedDemotionMembershipPivotSubject::query()->create(['name' => 'Demotion Veto Subject']);
    $target = User::query()->create([
        'name' => 'Demotion Target',
        'email' => 'demotion-target@example.com',
        'password' => 'secret',
    ]);

    AddMemberAction::make()->bootstrapOwner($subject, $this->user);
    AddMemberAction::make()->handle($subject, $target, MemberRole::Viewer);

    expect(fn () => TransferOwnershipAction::make()->handle($subject, $this->user, $target))
        ->toThrow(RuntimeException::class, 'Ownership transfer did not update both membership records.')
        ->and($subject->members()->wherePivot('role', MemberRole::Owner->spatieRoleName())->sole()->is($this->user))->toBeTrue()
        ->and($subject->members()->whereKey($target->getKey())->sole()->pivot->role)->toBe(MemberRole::Viewer->spatieRoleName())
        ->and(Role::query()->where('name', MemberRole::Admin->spatieRoleName())->exists())->toBeFalse();
});

final class VetoedDemotionMembershipPivotSubject extends Model
{
    use HasUuids;

    protected $table = 'test_subjects';

    protected $fillable = ['name'];

    public function membersTable(): string
    {
        return 'test_subject_members';
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, $this->membersTable(), 'test_subject_id', 'user_id')
            ->using(VetoedDemotionMembershipPivot::class)
            ->withPivot(['role', 'joined_at'])
            ->withTimestamps();
    }
}

final class VetoedDemotionMembershipPivot extends Pivot
{
    protected static function booted(): void
    {
        static::saving(static fn (self $pivot): bool => $pivot->getAttribute('role') !== MemberRole::Admin->spatieRoleName());
    }
}

final class VetoedMembershipPivotSubject extends Model
{
    use HasUuids;

    protected $table = 'test_subjects';

    public function membersTable(): string
    {
        return 'test_subject_members';
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, $this->membersTable(), 'test_subject_id', 'user_id')
            ->using(VetoedMembershipPivot::class)
            ->withPivot(['role', 'joined_at'])
            ->withTimestamps();
    }
}

final class VetoedMembershipPivot extends Pivot
{
    protected static function booted(): void
    {
        static::saving(static fn (): bool => false);
    }
}

it('protects initial ownership and transfers it only between existing members', function (): void {
    $target = User::query()->create(['name' => 'New owner', 'email' => 'new-owner@example.com', 'password' => 'secret']);

    expect(fn () => AddMemberAction::make()->handle($this->subject, $this->user, MemberRole::Owner))
        ->toThrow(AuthorizationException::class);

    AddMemberAction::make()->bootstrapOwner($this->subject, $this->user);
    AddMemberAction::make()->handle($this->subject, $target, MemberRole::Viewer);

    expect(fn () => AddMemberAction::make()->bootstrapOwner($this->subject, $target))->toThrow(AuthorizationException::class)
        ->and(fn () => RemoveMemberAction::make()->handle($this->subject, $this->user))->toThrow(AuthorizationException::class)
        ->and(fn () => ChangeMemberRoleAction::make()->handle($this->subject, $this->user, MemberRole::Admin))->toThrow(AuthorizationException::class)
        ->and(fn () => ChangeMemberRoleAction::make()->handle($this->subject, $target, MemberRole::Owner))->toThrow(AuthorizationException::class);

    TransferOwnershipAction::make()->handle($this->subject, $this->user, $target);

    expect($this->subject->members()->wherePivot('role', MemberRole::Owner->spatieRoleName())->sole()->is($target))->toBeTrue()
        ->and($this->subject->members()->whereKey($this->user->getKey())->sole()->pivot->role)->toBe(MemberRole::Admin->spatieRoleName())
        ->and(fn () => TransferOwnershipAction::make()->handle($this->subject, $this->user, $target))->toThrow(AuthorizationException::class);
});

it('rolls back both ownership role changes when authz assignment fails', function (): void {
    config()->set('authz.scopes.enabled', false);
    $target = User::query()->create(['name' => 'New owner', 'email' => 'new-owner@example.com', 'password' => 'secret']);

    AddMemberAction::make()->bootstrapOwner($this->subject, $this->user);
    AddMemberAction::run($this->subject, $target, MemberRole::Viewer);

    $api = Mockery::mock(RoleAdministrationApi::class);
    $api->shouldReceive('revokeRole')->once();
    $api->shouldReceive('ensureRole')->once()->andReturn(new RoleRecord('role-id', 'admin', 'web', (string) $this->subject->getKey()));
    $api->shouldReceive('assignRole')->once()->andThrow(new RuntimeException('Assignment failed'));
    $this->app->instance(RoleAdministrationApi::class, $api);
    $this->app->forgetInstance(SyncMembershipRolesAction::class);

    expect(fn () => TransferOwnershipAction::make()->handle($this->subject, $this->user, $target))
        ->toThrow(RuntimeException::class, 'Assignment failed')
        ->and($this->subject->members()->whereKey($this->user->getKey())->sole()->pivot->role)->toBe(MemberRole::Owner->spatieRoleName())
        ->and($this->subject->members()->whereKey($target->getKey())->sole()->pivot->role)->toBe(MemberRole::Viewer->spatieRoleName());
});

it('removes membership pivots and mapped roles during subject deletion but preserves users', function (): void {
    AddMemberAction::make()->bootstrapOwner($this->subject, $this->user);

    TestSubject::$vetoDeletion = true;

    try {
        expect($this->subject->delete())->toBeFalse()
            ->and($this->subject->members()->count())->toBe(1);
    } finally {
        TestSubject::$vetoDeletion = false;
    }

    expect($this->subject->delete())->toBeTrue()
        ->and($this->subject->members()->count())->toBe(0)
        ->and(User::query()->whereKey($this->user->getKey())->exists())->toBeTrue();

    setPermissionsTeamId($this->subject->getKey());

    try {
        $this->user->unsetRelation('roles');
        expect($this->user->hasRole(MemberRole::Owner->spatieRoleName()))->toBeFalse();
    } finally {
        setPermissionsTeamId(null);
    }
});
