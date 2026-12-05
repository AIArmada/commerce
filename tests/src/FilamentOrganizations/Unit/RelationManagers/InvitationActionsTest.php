<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentOrganizations\FilamentOrganizationsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\InvitationsRelationManager as BaseInvitationsRelationManager;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers\InvitationsRelationManager;
use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(FilamentOrganizationsTestCase::class);

function invitationAction(string $name, InvitationsRelationManager $manager): mixed
{
    $table = $manager->table(Table::make($manager));

    $action = collect($table->getHeaderActions())
        ->firstWhere(fn ($candidate): bool => $candidate->getName() === $name)
        ?? collect($table->getActions())
            ->firstWhere(fn ($candidate): bool => $candidate->getName() === $name);

    expect($action)->not->toBeNull();

    return $action->livewire($manager);
}

function invitationOrganization(string $name = 'Invitation Actions Org'): array
{
    $owner = User::factory()->create();
    $org = CreateOrganizationAction::make()->handle($owner, ['name' => $name]);

    test()->actingAs($owner);

    $manager = new InvitationsRelationManager;
    $manager->ownerRecord = $org;

    return [$org, $owner, $manager];
}

it('invites through the relation action', function (): void {
    [$org, $owner, $manager] = invitationOrganization();

    invitationAction('invite', $manager)->call([
        'data' => ['channel' => 'email', 'recipient' => 'invited-member@example.com', 'role' => MemberRole::Viewer->value],
    ]);

    expect($org->invitations()->where('recipient', 'invited-member@example.com')->exists())->toBeTrue();
});

it('revokes pending invitations through the row action', function (): void {
    [$org, $owner, $manager] = invitationOrganization();

    $invitation = app(InviteMemberAction::class)->handle($org, 'revoke-me@example.com', MemberRole::Viewer, $owner);

    expect($invitation->status)->toBe(InvitationStatus::Pending);

    invitationAction('revoke', $manager)->record($invitation)->call();

    $invitation->refresh();

    expect($invitation->status)->toBe(InvitationStatus::Revoked)
        ->and($invitation->revoked_at)->not->toBeNull();
});

it('hides revoke for settled invitations', function (): void {
    [$org, $owner, $manager] = invitationOrganization();

    $pending = app(InviteMemberAction::class)->handle($org, 'pending-one@example.com', MemberRole::Viewer, $owner);
    $revoked = app(InviteMemberAction::class)->handle($org, 'settled-one@example.com', MemberRole::Viewer, $owner);
    $revoked->transitionStatusTo(InvitationStatus::Revoked, $owner)->save();

    expect(invitationAction('revoke', $manager)->record($pending)->isVisible())->toBeTrue()
        ->and(invitationAction('revoke', $manager)->record($revoked->fresh())->isVisible())->toBeFalse();
});

it('refuses to revoke invitations from other organizations', function (): void {
    [$org, $owner, $manager] = invitationOrganization('Revoke Home Org');

    $otherOwner = User::factory()->create();
    $otherOrg = CreateOrganizationAction::make()->handle($otherOwner, ['name' => 'Revoke Other Org']);
    $foreign = app(InviteMemberAction::class)->handle($otherOrg, 'foreign-invite@example.com', MemberRole::Viewer, $otherOwner);

    try {
        invitationAction('revoke', $manager)->record($foreign)->call();

        $this->fail('Expected an HttpException for a foreign invitation.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(404);
    }

    expect($foreign->fresh()->status)->toBe(InvitationStatus::Pending);
});

it('refuses cross-subject revocation through the abstract invitation manager', function (): void {
    [$org, $owner] = invitationOrganization('Abstract Revoke Home');

    $manager = new class extends BaseInvitationsRelationManager
    {
        protected static function authorizeSubject(Model $subject): void {}
    };

    $manager->ownerRecord = $org;

    $otherOwner = User::factory()->create();
    $otherOrg = CreateOrganizationAction::make()->handle($otherOwner, ['name' => 'Abstract Revoke Other']);
    $foreign = app(InviteMemberAction::class)->handle($otherOrg, 'foreign-abstract@example.com', MemberRole::Viewer, $otherOwner);

    $table = $manager->table(Table::make($manager));
    $action = collect($table->getActions())->firstWhere(fn ($candidate): bool => $candidate->getName() === 'revoke');

    expect($action)->not->toBeNull();

    try {
        $action->livewire($manager)->record($foreign)->call();

        $this->fail('Expected an HttpException for a foreign invitation.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(404);
    }

    expect($foreign->fresh()->status)->toBe(InvitationStatus::Pending);
});

it('rejects an unregistered invitation channel', function (): void {
    [$org, $owner, $manager] = invitationOrganization();

    expect(fn () => invitationAction('invite', $manager)->call([
        'data' => ['channel' => 'not-registered', 'recipient' => 'recipient@example.com', 'role' => MemberRole::Viewer->value],
    ]))->toThrow(HttpException::class)
        ->and($org->invitations()->exists())->toBeFalse();
});

it('renders expired pending invitations as expired', function (): void {
    [$org, $owner, $manager] = invitationOrganization();
    $invitation = app(InviteMemberAction::class)->handle($org, 'expired@example.com', MemberRole::Viewer, $owner, now()->addMinute());

    $this->travel(2)->minutes();

    expect($invitation->status)->toBe(InvitationStatus::Pending)
        ->and(InvitationsRelationManager::effectiveStatus($invitation))->toBe(InvitationStatus::Expired);
    expect(fn () => invitationAction('revoke', $manager)->record($invitation)->call())->toThrow(HttpException::class);
});

it('rejects duplicate pending invitations at the relation action boundary', function (): void {
    [$org, $owner, $manager] = invitationOrganization();
    $invitation = app(InviteMemberAction::class)->handle($org, 'duplicate@example.com', MemberRole::Viewer, $owner);

    try {
        invitationAction('invite', $manager)->call([
            'data' => ['channel' => 'email', 'recipient' => 'DUPLICATE@example.com', 'role' => MemberRole::Admin->value],
        ]);

        $this->fail('Expected a controlled membership conflict.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(422);
    }

    expect($org->invitations()->where('recipient', 'duplicate@example.com')->count())->toBe(1)
        ->and($invitation->fresh()->role)->toBe(MemberRole::Viewer->spatieRoleName());
});
