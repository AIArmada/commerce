<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Organizations\OrganizationsTestCase;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Organizations\Actions\AddOrganizationMemberAction;
use AIArmada\Organizations\Actions\ArchiveOrganizationAction;
use AIArmada\Organizations\Actions\AssertOrganizationAccountCanBeDeletedAction;
use AIArmada\Organizations\Actions\ChangeOrganizationMemberRoleAction;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Actions\InviteOrganizationMemberAction;
use AIArmada\Organizations\Actions\MakeOrganizationPublicAction;
use AIArmada\Organizations\Actions\RemoveOrganizationMemberAction;
use AIArmada\Organizations\Actions\RestoreOrganizationAction;
use AIArmada\Organizations\Actions\SuspendOrganizationAction;
use AIArmada\Organizations\Actions\TransferOrganizationOwnershipAction;
use AIArmada\Organizations\Actions\UpdateOrganizationAction;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Authorization\OrganizationVisibilityTransitionAuthorizer;
use AIArmada\Organizations\Enums\OrganizationStatus;
use AIArmada\Organizations\Enums\OrganizationVisibility;
use AIArmada\Organizations\Extensions\OrganizationLifecycleHook;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(OrganizationsTestCase::class);

it('rejects creation input that would violate column limits or types', function (): void {
    $creator = User::factory()->create();

    expect(fn () => CreateOrganizationAction::make()->handle($creator, ['name' => str_repeat('n', 256)]))
        ->toThrow(InvalidArgumentException::class, '255 characters')
        ->and(fn () => CreateOrganizationAction::make()->handle($creator, ['name' => ['not-a-string']]))
        ->toThrow(InvalidArgumentException::class, 'name is required')
        ->and(fn () => CreateOrganizationAction::make()->handle($creator, ['name' => 'Ok', 'slug' => str_repeat('s', 256)]))
        ->toThrow(InvalidArgumentException::class, '255 characters')
        ->and(fn () => CreateOrganizationAction::make()->handle($creator, ['name' => 'Ok', 'description' => ['not-a-string']]))
        ->toThrow(InvalidArgumentException::class, 'description must be a string');
});

it('ignores lifecycle fields passed through mass assignment', function (): void {
    $organization = new Organization([
        'name' => 'Guarded Circle',
        'slug' => 'guarded-circle',
        'status' => OrganizationStatus::Archived->value,
        'visibility' => OrganizationVisibility::Public->value,
        'created_by' => (string) Str::uuid(),
        'published_at' => now(),
    ]);
    $organization->forceFill(['created_by' => (string) Str::uuid()]);
    $organization->save();

    expect($organization->fresh())
        ->status->toBe(OrganizationStatus::Active)
        ->visibility->toBe(OrganizationVisibility::Private)
        ->published_at->toBeNull();
});

it('refuses to publish a suspended or archived organization', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Inactive Circle']);

    SuspendOrganizationAction::make()->handle($organization, $creator);

    expect(fn () => MakeOrganizationPublicAction::make()->handle($organization->fresh(), $creator))
        ->toThrow(LogicException::class, 'Only active organizations can be made public');

    ArchiveOrganizationAction::make()->handle($organization->fresh(), $creator);

    expect(fn () => MakeOrganizationPublicAction::make()->handle($organization->fresh(), $creator))
        ->toThrow(LogicException::class, 'Only active organizations can be made public');
});

it('restores a public organization back to private instead of re-publishing it', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Republished Circle']);

    MakeOrganizationPublicAction::make()->handle($organization, $creator);
    SuspendOrganizationAction::make()->handle($organization->fresh(), $creator);
    RestoreOrganizationAction::make()->handle($organization->fresh(), $creator);

    $restored = $organization->fresh();

    expect($restored)
        ->status->toBe(OrganizationStatus::Active)
        ->visibility->toBe(OrganizationVisibility::Private)
        ->published_at->toBeNull()
        ->privatized_at->not->toBeNull();
});

it('requires visibility authorization when restoring a public organization to private', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Guarded Restore Circle']);

    MakeOrganizationPublicAction::make()->handle($organization, $creator);
    SuspendOrganizationAction::make()->handle($organization->fresh(), $creator);

    $denying = new class implements OrganizationVisibilityTransitionAuthorizer
    {
        public ?OrganizationVisibility $requested = null;

        public function authorize(Model $actor, Organization $organization, OrganizationVisibility $target): void
        {
            $this->requested = $target;

            throw new AuthorizationException('Visibility transition denied.');
        }
    };
    app()->instance(OrganizationVisibilityTransitionAuthorizer::class, $denying);

    expect(fn () => RestoreOrganizationAction::make()->handle($organization->fresh(), $creator))
        ->toThrow(AuthorizationException::class, 'Visibility transition denied.');

    expect($denying->requested)->toBe(OrganizationVisibility::Private)
        ->and($organization->fresh()->status)->toBe(OrganizationStatus::Suspended)
        ->and($organization->fresh()->visibility)->toBe(OrganizationVisibility::Public);

    $allowing = new class implements OrganizationVisibilityTransitionAuthorizer
    {
        public function authorize(Model $actor, Organization $organization, OrganizationVisibility $target): void {}
    };
    app()->instance(OrganizationVisibilityTransitionAuthorizer::class, $allowing);

    RestoreOrganizationAction::make()->handle($organization->fresh(), $creator);

    expect($organization->fresh()->status)->toBe(OrganizationStatus::Active)
        ->and($organization->fresh()->visibility)->toBe(OrganizationVisibility::Private);
});

it('denies unknown abilities even for owners and admins', function (): void {
    $creator = User::factory()->create();
    $admin = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Strict Circle']);
    AddMemberAction::make()->handle($organization, $admin, MemberRole::Admin);

    $authorization = app(OrganizationAuthorization::class);

    expect(fn () => $authorization->authorize($creator, $organization, 'organization.typo-ability'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $authorization->authorize($admin, $organization, 'organization.typo-ability'))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $authorization->authorize($creator, $organization, 'organization.transferOwnership'))
        ->not->toThrow(AuthorizationException::class)
        ->and(fn () => $authorization->authorize($admin, $organization, 'organization.changeStatus'))
        ->not->toThrow(AuthorizationException::class);
});

it('rejects an ownership transfer target from a different member model', function (): void {
    $creator = User::factory()->create();
    $member = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Typed Circle']);
    AddMemberAction::make()->handle($organization, $member, MemberRole::Admin);

    $otherOrg = CreateOrganizationAction::make()->handle($creator, ['name' => 'Unrelated Circle']);
    $otherOrg->id = $member->getKey();
    $otherOrg->save();

    expect(fn () => TransferOrganizationOwnershipAction::make()->handle($organization, $creator, $otherOrg->refresh()))
        ->toThrow(InvalidArgumentException::class, 'membership user model');
});

it('rejects publication using a stale active organization instance', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Stale Circle']);
    $stale = $organization->fresh();

    SuspendOrganizationAction::make()->handle($organization, $creator);

    expect(fn () => MakeOrganizationPublicAction::make()->handle($stale, $creator))
        ->toThrow(LogicException::class, 'Only active organizations can be made public');

    expect($organization->fresh()->isPublic())->toBeFalse();
});

it('denies a former owner attempting to transfer ownership again', function (): void {
    $creator = User::factory()->create();
    $newOwner = User::factory()->create();
    $other = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Single Owner Circle']);
    AddMemberAction::make()->handle($organization, $newOwner, MemberRole::Admin);
    AddMemberAction::make()->handle($organization, $other, MemberRole::Admin);

    TransferOrganizationOwnershipAction::make()->handle($organization, $creator, $newOwner);

    expect(fn () => TransferOrganizationOwnershipAction::make()->handle($organization, $creator, $other))
        ->toThrow(AuthorizationException::class);
    expect($organization->fresh()->ownerMember()->first()->is($newOwner))->toBeTrue();
});

it('authorizes ordinary organization member writes against current membership', function (): void {
    $creator = User::factory()->create();
    $admin = User::factory()->create();
    $target = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Member Authorization']);
    app(AddOrganizationMemberAction::class)->handle($organization, $creator, $admin, MemberRole::Admin);
    app(AddOrganizationMemberAction::class)->handle($organization, $admin, $target, MemberRole::Viewer);
    app(ChangeOrganizationMemberRoleAction::class)->handle($organization, $creator, $admin, MemberRole::Viewer);

    expect(fn () => app(RemoveOrganizationMemberAction::class)->handle($organization, $admin, $target))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(InviteOrganizationMemberAction::class)->handle($organization, $creator, 'owner@example.com', MemberRole::Owner))
        ->toThrow(AuthorizationException::class);

    expect($organization->members()->whereKey($target->getKey())->exists())->toBeTrue();
});

it('authorizes member email lookup before resolving the target', function (): void {
    $creator = User::factory()->create();
    $viewer = User::factory()->create();
    $target = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Private Member Lookup']);
    $action = app(AddOrganizationMemberAction::class);
    $action->handle($organization, $creator, $viewer, MemberRole::Viewer);

    expect(fn () => $action->handle($organization, $viewer, $target->email, MemberRole::Viewer))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $action->handle($organization, $viewer, 'missing@example.test', MemberRole::Viewer))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $action->handle($organization, $creator, 'missing@example.test', MemberRole::Viewer))
        ->toThrow(ValidationException::class);

    $action->handle($organization, $creator, mb_strtoupper($target->email), MemberRole::Viewer);

    expect($organization->members()->whereKey($target->getKey())->exists())->toBeTrue();
});

it('looks up member emails through the indexed column before a case-insensitive fallback', function (): void {
    $creator = User::factory()->create();
    $exact = User::factory()->create(['email' => 'exact-indexed@example.test']);
    $mixed = User::factory()->create(['email' => 'MixedCase-' . uniqid() . '@Example.TEST']);
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Indexed Email Lookup']);
    $action = app(AddOrganizationMemberAction::class);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $action->handle($organization, $creator, mb_strtoupper($exact->email), MemberRole::Viewer);
        $exactQueries = DB::getQueryLog();

        DB::flushQueryLog();
        $action->handle($organization, $creator, mb_strtolower($mixed->email), MemberRole::Viewer);
        $fallbackQueries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $exactEmailQueries = collect($exactQueries)
        ->pluck('query')
        ->filter(static fn (string $query): bool => str_contains($query, 'email'))
        ->values()
        ->all();

    expect($exactEmailQueries)->toHaveCount(1)
        ->and($exactEmailQueries[0])->toContain('"email" = ?')
        ->and($exactEmailQueries[0])->not->toContain('LOWER(email)');

    $fallbackEmailQueries = collect($fallbackQueries)
        ->pluck('query')
        ->filter(static fn (string $query): bool => str_contains($query, 'email'))
        ->values()
        ->all();

    expect($fallbackEmailQueries)->toHaveCount(2)
        ->and($fallbackEmailQueries[0])->toContain('"email" = ?')
        ->and($fallbackEmailQueries[1])->toContain('LOWER(email) = ?')
        ->and($organization->members()->whereKey($exact->getKey())->exists())->toBeTrue()
        ->and($organization->members()->whereKey($mixed->getKey())->exists())->toBeTrue();
});

it('rejects ambiguous member email fallback matches', function (): void {
    $creator = User::factory()->create();
    $upper = User::factory()->create(['email' => 'Ambiguous-User@Example.TEST']);
    $shouting = User::factory()->create(['email' => 'AMBIGUOUS-USER@Example.TEST']);
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Ambiguous Email Lookup']);
    $action = app(AddOrganizationMemberAction::class);

    expect(fn () => $action->handle($organization, $creator, mb_strtolower($upper->email), MemberRole::Viewer))
        ->toThrow(ValidationException::class, 'Multiple members match this email address.');

    expect($organization->members()->whereKey($upper->getKey())->exists())->toBeFalse()
        ->and($organization->members()->whereKey($shouting->getKey())->exists())->toBeFalse();
});

it('rejects membership mutations using an unrelated model with the same key', function (): void {
    $creator = User::factory()->create();
    $member = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Member Model Guard']);
    app(AddOrganizationMemberAction::class)->handle($organization, $creator, $member, MemberRole::Viewer);
    $unrelated = new Organization;
    $unrelated->setAttribute('id', $member->getKey());

    expect(fn () => app(AddOrganizationMemberAction::class)->handle($organization, $creator, $unrelated, MemberRole::Admin))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(ChangeOrganizationMemberRoleAction::class)->handle($organization, $creator, $unrelated, MemberRole::Admin))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RemoveOrganizationMemberAction::class)->handle($organization, $creator, $unrelated))
        ->toThrow(InvalidArgumentException::class);

    expect($organization->members()->whereKey($member->getKey())->exists())->toBeTrue();
});

it('rejects organization creation by an unrelated model with a matching member key', function (): void {
    $creator = User::factory()->create();
    $unrelated = new Organization;
    $unrelated->setAttribute('id', $creator->getKey());

    expect(fn () => CreateOrganizationAction::make()->handle($unrelated, ['name' => 'Forged Creator']))
        ->toThrow(InvalidArgumentException::class, 'creator must use the organization member model');

    expect(Organization::query()->where('name', 'Forged Creator')->exists())->toBeFalse();
});

it('rejects an unsaved creator carrying an existing user key', function (): void {
    $creator = User::factory()->create();
    $unsaved = new User;
    $unsaved->setAttribute($creator->getKeyName(), $creator->getKey());

    expect(fn () => CreateOrganizationAction::make()->handle($unsaved, ['name' => 'Unsaved Creator']))
        ->toThrow(InvalidArgumentException::class, 'creator must use the organization member model and be persisted');

    expect(Organization::query()->where('name', 'Unsaved Creator')->exists())->toBeFalse();
});

it('does not create membership or invoke a lifecycle hook when organization creation is cancelled', function (): void {
    $creator = User::factory()->create();
    $hook = Mockery::mock(OrganizationLifecycleHook::class);
    $hook->shouldNotReceive('created');
    app()->instance(OrganizationLifecycleHook::class, $hook);

    Organization::creating(fn (): bool => false);

    expect(fn () => CreateOrganizationAction::make()->handle($creator, ['name' => 'Cancelled Circle']))
        ->toThrow(RuntimeException::class, 'Organization save was cancelled.');

    expect(Organization::query()->where('name', 'Cancelled Circle')->exists())->toBeFalse();
});

it('does not invoke publication hooks when a visibility transition is cancelled', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Private Circle']);
    $hook = Mockery::mock(OrganizationLifecycleHook::class);
    $hook->shouldNotReceive('visibilityChanged');
    app()->instance(OrganizationLifecycleHook::class, $hook);

    Organization::saving(fn (Organization $record): ?bool => $record->is($organization) ? false : null);

    expect(fn () => MakeOrganizationPublicAction::make()->handle($organization, $creator))
        ->toThrow(RuntimeException::class, 'Organization save was cancelled.');

    expect($organization->fresh()->visibility)->toBe(OrganizationVisibility::Private)
        ->and($organization->fresh()->published_at)->toBeNull();
});

it('rejects a cancelled organization update instead of reporting success', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Original Circle']);

    Organization::saving(fn (Organization $record): ?bool => $record->is($organization) ? false : null);

    expect(fn () => app(UpdateOrganizationAction::class)->handle($organization, $creator, ['name' => 'Changed Circle']))
        ->toThrow(RuntimeException::class, 'Organization save was cancelled.');

    expect($organization->fresh()->name)->toBe('Original Circle');
});

it('defers lifecycle hooks until the outermost transaction commits and drops them on rollback', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Hook Circle']);

    $hook = Mockery::mock(OrganizationLifecycleHook::class);
    $hook->shouldReceive('statusChanged')->once();
    app()->instance(OrganizationLifecycleHook::class, $hook);

    try {
        DB::transaction(function () use ($creator, $organization): void {
            ArchiveOrganizationAction::make()->handle($organization, $creator);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback');
    }

    expect($organization->fresh()->status)->toBe(OrganizationStatus::Active);

    ArchiveOrganizationAction::make()->handle($organization->fresh(), $creator);

    expect($organization->fresh()->status)->toBe(OrganizationStatus::Archived);
});

it('canonicalizes organization slugs and truncates generated suffixes to the column limit', function (): void {
    $creator = User::factory()->create();

    $organization = CreateOrganizationAction::make()->handle($creator, [
        'name' => 'Canonical Slug',
        'slug' => '  Hello World  ',
    ]);

    expect($organization->slug)->toBe('hello-world');

    $updated = app(UpdateOrganizationAction::class)->handle($organization, $creator, [
        'slug' => '  Updated Slug  ',
    ]);

    expect($updated->slug)->toBe('updated-slug');

    $base = str_repeat('a', 255);
    $first = CreateOrganizationAction::make()->handle($creator, ['name' => 'Long Slug One', 'slug' => $base]);
    $second = CreateOrganizationAction::make()->handle($creator, ['name' => 'Long Slug Two', 'slug' => $base]);

    expect(mb_strlen($first->slug))->toBe(255)
        ->and(mb_strlen($second->slug))->toBe(255)
        ->and($second->slug)->toEndWith('-2');

    $sameSlug = app(UpdateOrganizationAction::class)->handle($organization->fresh(), $creator, ['slug' => 'updated-slug']);

    expect($sameSlug->slug)->toBe('updated-slug');

    expect(fn () => app(UpdateOrganizationAction::class)->handle($organization->fresh(), $creator, ['slug' => $first->slug]))
        ->toThrow(ValidationException::class);
});

it('defers membership hooks until the outermost transaction commits and drops them on rollback', function (): void {
    $creator = User::factory()->create();
    $member = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Membership Hook Circle']);
    app(AddOrganizationMemberAction::class)->handle($organization, $creator, $member, MemberRole::Viewer);

    $hook = Mockery::mock(MembershipHook::class);
    $hook->shouldReceive('onMemberRoleChanged')->once();
    app()->instance(MembershipHook::class, $hook);

    try {
        DB::transaction(function () use ($creator, $member, $organization): void {
            app(ChangeOrganizationMemberRoleAction::class)->handle($organization, $creator, $member, MemberRole::Admin);

            throw new RuntimeException('rollback membership');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback membership');
    }

    expect($organization->members()->whereKey($member->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Viewer->spatieRoleName());

    app(ChangeOrganizationMemberRoleAction::class)->handle($organization->fresh(), $creator, $member, MemberRole::Admin);

    expect($organization->members()->whereKey($member->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Admin->spatieRoleName());
});

it('rejects an organization actor with a colliding member primary key', function (): void {
    $creator = User::factory()->create();
    $target = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Actor Identity Circle']);
    AddMemberAction::make()->handle($organization, $target, MemberRole::Admin);

    $impostor = new Organization;
    $impostor->setAttribute($impostor->getKeyName(), $creator->getKey());
    $impostor->exists = true;

    expect(fn () => app(OrganizationAuthorization::class)->authorize($impostor, $organization, 'organization.manageMembers'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => TransferOrganizationOwnershipAction::make()->handle($organization, $impostor, $target))
        ->toThrow(AuthorizationException::class);

    expect($organization->ownerMember()->first()?->is($creator))->toBeTrue();
});

it('rejects reuse of a membership subject lock after its operation', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Expired Lock']);
    $lock = LockedMembershipSubject::run($organization, fn ($locked) => $locked);

    expect(fn () => $lock->subject())->toThrow(LogicException::class);
});

it('allocates the first available slug from a single bounded collision query', function (): void {
    $creator = User::factory()->create();
    foreach (['collision', 'collision-2', 'collision-4'] as $slug) {
        CreateOrganizationAction::make()->handle($creator, ['name' => 'Collision', 'slug' => $slug]);
    }

    $method = new ReflectionMethod(CreateOrganizationAction::class, 'uniqueSlug');
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        expect($method->invoke(CreateOrganizationAction::make(), 'collision'))->toBe('collision-3');
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($queries)->toHaveCount(1);
});

it('requires explicit organization ownership transfer and membership removal before account deletion', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $unrelated = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Account Lifecycle Circle']);
    AddMemberAction::make()->handle($organization, $member, MemberRole::Admin);
    $guard = app(AssertOrganizationAccountCanBeDeletedAction::class);

    expect(fn () => $guard->handle($owner))->toThrow(AuthorizationException::class, 'Transfer organization ownership')
        ->and(fn () => $guard->handle($member))->toThrow(AuthorizationException::class, 'Remove organization memberships')
        ->and(fn () => $guard->handle($unrelated))->not->toThrow(AuthorizationException::class);

    TransferOrganizationOwnershipAction::make()->handle($organization, $owner, $member);
    expect(fn () => $guard->handle($owner))->toThrow(AuthorizationException::class, 'Remove organization memberships');

    app(RemoveOrganizationMemberAction::class)->handle($organization, $member, $owner);

    expect(fn () => $guard->handle($owner))->not->toThrow(AuthorizationException::class)
        ->and($organization->ownerMember()->sole()->is($member))->toBeTrue()
        ->and($organization->members()->whereKey($owner->getKey())->exists())->toBeFalse();
});
