<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AcceptInvitationAction;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Events\MembershipInvitationAccepted;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    Event::fake([MembershipInvitationAccepted::class]);

    $this->subject = TestSubject::query()->create(['name' => 'Test Subject']);
    $this->inviter = User::query()->create([
        'name' => 'Inviter',
        'email' => 'inviter@app.com',
        'password' => 'secret',
    ]);
    $this->acceptor = User::query()->create([
        'name' => 'Acceptor',
        'email' => 'acceptor@app.com',
        'password' => 'secret',
    ]);
    $this->invitation = $this->withMembershipOwner(fn (): MembershipInvitation => $this->createInvitation([
        'subject_type' => $this->subject->getMorphClass(),
        'subject_id' => $this->subject->getKey(),
        'recipient' => 'acceptor@app.com',
        'role' => MemberRole::Admin->spatieRoleName(),
        'invited_by' => $this->inviter->getKey(),
        'expires_at' => now()->addDays(7),
    ]));
});

it('creates invitations in the active owner scope', function (): void {
    $owner = OwnerContext::resolve();
    $ownerConfig = MembershipInvitation::ownerScopeConfig();

    expect($owner)->not->toBeNull()
        ->and($ownerConfig->enabled)->toBeTrue()
        ->and($ownerConfig->autoAssignOnCreate)->toBeTrue()
        ->and($this->invitation->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $this->invitation->owner_id)->toBe((string) $owner->getKey())
        ->and(MembershipInvitation::query()->find($this->invitation->id))->not->toBeNull();
});

it('accepts a valid invitation', function (): void {
    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );

    expect($this->invitation->fresh())
        ->accepted_at->not->toBeNull()
        ->accepted_by->toBe($this->acceptor->getKey());
});

it('rejects replaying an accepted invitation', function (): void {
    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );

    expect(fn () => AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    ))->toThrow(RuntimeException::class, 'Invitation is no longer valid.');

    expect($this->subject->members()->count())->toBe(1);
});

it('adds user as member on acceptance', function (): void {
    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );

    $this->subject->load('members');
    expect($this->subject->members)->toHaveCount(1);
});

it('dispatches MembershipInvitationAccepted event', function (): void {
    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );

    Event::assertDispatched(MembershipInvitationAccepted::class);
});

it('throws on expired invitation', function (): void {
    $this->invitation->transitionStatusTo(InvitationStatus::Expired)->save();

    $this->expectException(RuntimeException::class);

    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );
});

it('throws on revoked invitation', function (): void {
    $this->invitation->transitionStatusTo(InvitationStatus::Revoked, $this->inviter)->save();

    $this->expectException(RuntimeException::class);

    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );
});

it('throws on already accepted invitation', function (): void {
    $this->invitation->transitionStatusTo(InvitationStatus::Accepted, $this->acceptor)->save();

    $this->expectException(RuntimeException::class);

    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );
});

it('rejects an accepting user who does not own the recipient identity', function (): void {
    $otherUser = User::query()->create([
        'name' => 'Other User',
        'email' => 'other@app.com',
        'password' => 'secret',
    ]);

    expect(fn () => AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $otherUser,
    ))->toThrow(RuntimeException::class, 'Invitation recipient identity could not be verified.');

    expect($this->invitation->fresh()->accepted_at)->toBeNull();
});

it('rolls back acceptance when role assignment fails', function (): void {
    $userWithoutRoles = new MembershipUserWithoutRoles;
    $userWithoutRoles->setAttribute('id', $this->acceptor->getKey());
    $userWithoutRoles->setAttribute('email', $this->acceptor->email);
    $userWithoutRoles->exists = true;

    expect(fn () => AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $userWithoutRoles,
    ))->toThrow(InvalidArgumentException::class);

    expect($this->invitation->fresh()->accepted_at)->toBeNull()
        ->and($this->subject->members()->count())->toBe(0);
});

it('does not dispatch lifecycle side effects for a rolled back host transaction', function (): void {
    DB::beginTransaction();

    try {
        AcceptInvitationAction::make()->handle(invitation: $this->invitation, user: $this->acceptor);
        Event::assertNotDispatched(MembershipInvitationAccepted::class);
    } finally {
        DB::rollBack();
    }

    Event::assertNotDispatched(MembershipInvitationAccepted::class);
    expect($this->invitation->fresh()->accepted_at)->toBeNull();
});

class MembershipUserWithoutRoles extends Model
{
    use HasUuids;

    protected $table = 'users';
}

it('accepts invitations when membership owner scoping is disabled', function (): void {
    config()->set('membership.owner.enabled', false);

    AcceptInvitationAction::make()->handle(
        invitation: $this->invitation,
        user: $this->acceptor,
    );

    expect($this->invitation->fresh())
        ->accepted_at->not->toBeNull()
        ->accepted_by->toBe($this->acceptor->getKey());
});
