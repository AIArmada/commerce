<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentOrganizations\FilamentOrganizationsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers\MembersRelationManager;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(FilamentOrganizationsTestCase::class);

function memberAction(string $name, MembersRelationManager $manager): mixed
{
    $table = $manager->table(Table::make($manager));

    $action = collect($table->getHeaderActions())
        ->firstWhere(fn ($candidate): bool => $candidate->getName() === $name)
        ?? collect($table->getActions())
            ->firstWhere(fn ($candidate): bool => $candidate->getName() === $name);

    expect($action)->not->toBeNull();

    return $action->livewire($manager);
}

function memberOrganization(): array
{
    $owner = User::factory()->create();
    $org = CreateOrganizationAction::make()->handle($owner, ['name' => 'Member Actions Org']);

    test()->actingAs($owner);

    $manager = new MembersRelationManager;
    $manager->ownerRecord = $org;

    return [$org, $owner, $manager];
}

it('does not expose platform-wide direct addition for organizations', function (): void {
    [$org, $owner, $manager] = memberOrganization();
    $candidate = User::factory()->create();

    expect(collect($manager->table(Table::make($manager))->getHeaderActions())->contains(fn ($action): bool => $action->getName() === 'addMember'))->toBeFalse()
        ->and($org->members()->whereKey($candidate->getKey())->exists())->toBeFalse();
});

it('changes and removes members through the row actions', function (): void {
    [$org, $owner, $manager] = memberOrganization();
    $member = User::factory()->create();

    app(AddMemberAction::class)->handle($org, $member, MemberRole::Viewer);

    $row = $org->members()->whereKey($member->getKey())->firstOrFail();

    memberAction('changeRole', $manager)->record($row)->call([
        'data' => ['role' => MemberRole::Editor->value],
    ]);

    expect((string) $org->members()->whereKey($member->getKey())->firstOrFail()->getRelationValue('pivot')->role)
        ->toBe(MemberRole::Editor->spatieRoleName());

    memberAction('remove', $manager)->record($row->fresh())->call();

    expect($org->members()->whereKey($member->getKey())->exists())->toBeFalse();
});

it('refuses to remove a member of another organization', function (): void {
    [$org, $owner, $manager] = memberOrganization();
    $foreignOwner = User::factory()->create();
    $foreignOrg = CreateOrganizationAction::make()->handle($foreignOwner, ['name' => 'Foreign']);
    $foreign = User::factory()->create();
    app(AddMemberAction::class)->handle($foreignOrg, $foreign, MemberRole::Viewer);

    expect(fn () => memberAction('remove', $manager)->record($foreign)->call())->toThrow(AuthorizationException::class)
        ->and($foreignOrg->members()->whereKey($foreign->getKey())->exists())->toBeTrue();
});

it('rejects changing or removing a foreign member consistently', function (): void {
    [$org, $owner, $manager] = memberOrganization();
    $foreignOwner = User::factory()->create();
    $foreignOrg = CreateOrganizationAction::make()->handle($foreignOwner, ['name' => 'Foreign organization']);
    $foreign = User::factory()->create();
    app(AddMemberAction::class)->handle($foreignOrg, $foreign, MemberRole::Viewer);

    expect(fn () => memberAction('changeRole', $manager)->record($foreign)->call([
        'data' => ['role' => MemberRole::Editor->value],
    ]))->toThrow(AuthorizationException::class)
        ->and(fn () => memberAction('remove', $manager)->record($foreign)->call())->toThrow(AuthorizationException::class)
        ->and($foreignOrg->members()->whereKey($foreign->getKey())->firstOrFail()->getRelationValue('pivot')->role)->toBe(MemberRole::Viewer->spatieRoleName());
});

it('prevents administrators from changing or removing the organization owner', function (): void {
    [$org, $owner, $manager] = memberOrganization();
    $admin = User::factory()->create();
    app(AddMemberAction::class)->handle($org, $admin, MemberRole::Admin);

    $this->actingAs($admin);

    $row = $org->members()->whereKey($owner->getKey())->firstOrFail();

    expect(fn () => memberAction('changeRole', $manager)->record($row)->call([
        'data' => ['role' => MemberRole::Viewer->value],
    ]))->toThrow(AuthorizationException::class)
        ->and(fn () => memberAction('remove', $manager)->record($row)->call())->toThrow(AuthorizationException::class)
        ->and($org->members()->whereKey($owner->getKey())->firstOrFail()->getRelationValue('pivot')->role)->toBe(MemberRole::Owner->spatieRoleName());
});

it('rejects self-demotion and self-removal', function (string $action): void {
    [$org, $owner, $manager] = memberOrganization();
    $admin = User::factory()->create();
    app(AddMemberAction::class)->handle($org, $admin, MemberRole::Admin);

    $this->actingAs($admin);

    $row = $org->members()->whereKey($admin->getKey())->firstOrFail();

    try {
        memberAction($action, $manager)->record($row)->call(
            $action === 'changeRole' ? ['data' => ['role' => MemberRole::Viewer->value]] : [],
        );

        $this->fail('Self-mutation must be forbidden.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }

    expect($org->members()->whereKey($admin->getKey())->firstOrFail()->getRelationValue('pivot')->role)->toBe(MemberRole::Admin->spatieRoleName());
})->with(['changeRole', 'remove']);
