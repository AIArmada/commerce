<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Organizations\OrganizationsTestCase;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ChangeMemberRoleAction;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\ArchiveOrganizationAction;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Actions\MakeOrganizationPrivateAction;
use AIArmada\Organizations\Actions\MakeOrganizationPublicAction;
use AIArmada\Organizations\Actions\RestoreOrganizationAction;
use AIArmada\Organizations\Actions\TransferOrganizationOwnershipAction;
use AIArmada\Organizations\Actions\UpdateOrganizationAction;
use AIArmada\Organizations\Enums\OrganizationStatus;
use AIArmada\Organizations\Enums\OrganizationVisibility;
use AIArmada\Organizations\Http\Middleware\CurrentOrganizationMiddleware;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(OrganizationsTestCase::class);

it('hydrates active private defaults before persistence', function (): void {
    $organization = new Organization;

    expect($organization->status)->toBe(OrganizationStatus::Active)
        ->and($organization->visibility)->toBe(OrganizationVisibility::Private);
});

it('creates a private organization with exactly one owner', function (): void {
    $creator = User::factory()->create();

    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Knowledge Circle']);

    expect($organization)
        ->toBeInstanceOf(Organization::class)
        ->status->toBe(OrganizationStatus::Active)
        ->visibility->toBe(OrganizationVisibility::Private)
        ->created_by->toBe($creator->getKey());

    expect($organization->ownerMember()->count())->toBe(1)
        ->and($organization->ownerMember()->first()?->is($creator))->toBeTrue();
});

it('rejects an ownership transfer to a non-member target', function (): void {
    $creator = User::factory()->create();
    $outsider = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Guarded Circle']);

    expect(fn () => TransferOrganizationOwnershipAction::make()->handle($organization, $creator, $outsider))
        ->toThrow(RuntimeException::class, 'already be a member');
});

it('does not allow a second owner through generic membership actions', function (): void {
    $creator = User::factory()->create();
    $secondUser = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Safe Circle']);

    expect(fn () => AddMemberAction::make()->handle($organization, $secondUser, MemberRole::Owner))
        ->toThrow(AuthorizationException::class, 'initial ownership assignment or ownership transfer');
});

it('transitions visibility without changing lifecycle status', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Visible Circle']);

    MakeOrganizationPublicAction::make()->handle($organization, $creator);
    $organization->refresh();

    expect($organization->visibility)->toBe(OrganizationVisibility::Public)
        ->and($organization->status)->toBe(OrganizationStatus::Active)
        ->and($organization->published_at)->not->toBeNull();

    MakeOrganizationPrivateAction::make()->handle($organization, $creator);
    expect($organization->fresh()->visibility)->toBe(OrganizationVisibility::Private)
        ->and($organization->fresh()->status)->toBe(OrganizationStatus::Active)
        ->and($organization->fresh()->published_at)->toBeNull();
});

it('retains terminal lifecycle timestamps after restoration', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Lifecycle Circle']);

    ArchiveOrganizationAction::make()->handle($organization, $creator);
    $archivedAt = $organization->fresh()->archived_at;

    RestoreOrganizationAction::make()->handle($organization, $creator);

    expect($organization->fresh())
        ->status->toBe(OrganizationStatus::Active)
        ->archived_at->toEqual($archivedAt);
});

it('uses the secure config fallback when the route does not override it', function (): void {
    config()->set('organizations.middleware.require_context', true);

    expect(fn () => (new CurrentOrganizationMiddleware)->handle(
        Request::create('/'),
        fn (): never => throw new RuntimeException('The request should not be called.'),
    ))->toThrow(LogicException::class, 'NullCurrentOrganizationResolver');
});

it('allows an explicit global route override', function (): void {
    config()->set('organizations.middleware.require_context', true);

    $result = (new CurrentOrganizationMiddleware)->handle(
        Request::create('/'),
        fn (): string => 'ok',
        'false',
    );

    expect($result)->toBe('ok');
});

it('transfers ownership transactionally and protects the new owner against stale membership mutations', function (): void {
    $creator = User::factory()->create();
    $target = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Protected Owner']);
    AddMemberAction::make()->handle($organization, $target, MemberRole::Admin);
    $stale = $organization->fresh();

    TransferOrganizationOwnershipAction::make()->handle($organization, $creator, $target);
    $organization->refresh();

    expect($organization->created_by)->toBe($creator->getKey())
        ->and($organization->members()->whereKey($creator->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Admin->spatieRoleName());

    expect(fn () => RemoveMemberAction::make()->handle($organization, $target))
        ->toThrow(AuthorizationException::class, 'Protected membership role.');

    expect(fn () => AddMemberAction::make()->handle($stale, $target, MemberRole::Admin))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => ChangeMemberRoleAction::make()->handle($stale, $target, MemberRole::Admin))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => RemoveMemberAction::make()->handle($stale, $target))
        ->toThrow(AuthorizationException::class);

    expect($organization->ownerMember()->count())->toBe(1)
        ->and($organization->ownerMember()->first()?->is($target))->toBeTrue();
});

it('rejects a second organization owner at the database boundary', function (): void {
    $creator = User::factory()->create();
    $secondUser = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Database Protected Circle']);

    expect(fn () => DB::transaction(fn () => DB::table($organization->membersTable())->insert([
        'id' => (string) Str::uuid(),
        'organization_id' => $organization->getKey(),
        'user_id' => $secondUser->getKey(),
        'role' => MemberRole::Owner->spatieRoleName(),
    ])))->toThrow(UniqueConstraintViolationException::class);

    expect($organization->ownerMember()->count())->toBe(1);
});

it('retries organization creation only on the organizations_slug_unique constraint', function (): void {
    $creator = User::factory()->create();
    $attempts = 0;
    $event = 'eloquent.creating: ' . Organization::class;
    $dispatcher = Organization::getEventDispatcher();

    Organization::creating(function (Organization $organization) use (&$attempts, $creator): void {
        $attempts++;

        if ($attempts === 1) {
            DB::table($organization->getTable())->insert([
                'id' => (string) Str::uuid(),
                'name' => 'Competing Organization',
                'slug' => $organization->slug,
                'status' => OrganizationStatus::Active->value,
                'visibility' => OrganizationVisibility::Private->value,
                'created_by' => (string) $creator->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    try {
        $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Race Circle']);
    } finally {
        $dispatcher?->forget($event);
    }

    expect($attempts)->toBe(2)
        ->and($organization->exists)->toBeTrue()
        ->and($organization->slug)->toBe('race-circle');
});

it('propagates non-slug unique constraint violations without retrying organization creation', function (): void {
    $creator = User::factory()->create();
    $existing = CreateOrganizationAction::make()->handle($creator, ['name' => 'Existing Circle']);
    $attempts = 0;
    $event = 'eloquent.creating: ' . Organization::class;
    $dispatcher = Organization::getEventDispatcher();

    Organization::creating(function (Organization $organization) use (&$attempts, $existing): void {
        $attempts++;
        $organization->setAttribute('id', $existing->getKey());
    });

    $caught = null;

    try {
        CreateOrganizationAction::make()->handle($creator, ['name' => 'Conflict Circle']);
    } catch (UniqueConstraintViolationException $exception) {
        $caught = $exception;
    } finally {
        $dispatcher?->forget($event);
    }

    expect($caught)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($caught?->index)->toBe($existing->getTable() . '_pkey')
        ->and($attempts)->toBe(1);
});

it('reports a concurrent slug update collision as a validation failure', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Race Update Circle']);
    $competitor = CreateOrganizationAction::make()->handle($creator, ['name' => 'Competing Update Circle']);
    $event = 'eloquent.updating: ' . Organization::class;
    $dispatcher = Organization::getEventDispatcher();
    $injected = false;

    Organization::updating(function (Organization $record) use (&$injected, $competitor, $organization): void {
        if ($injected || ! $record->is($organization)) {
            return;
        }

        $injected = true;
        DB::table($record->getTable())->where('id', $competitor->getKey())->update(['slug' => $record->slug]);
    });

    try {
        expect(fn () => app(UpdateOrganizationAction::class)->handle($organization, $creator, ['slug' => 'Contested Slug']))
            ->toThrow(ValidationException::class, 'The organization slug has already been taken.');
    } finally {
        $dispatcher?->forget($event);
    }

    expect($injected)->toBeTrue()
        ->and($organization->fresh()->slug)->toBe('race-update-circle')
        ->and($competitor->fresh()->slug)->toBe('competing-update-circle');
});
