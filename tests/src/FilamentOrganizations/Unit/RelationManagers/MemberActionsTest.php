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
