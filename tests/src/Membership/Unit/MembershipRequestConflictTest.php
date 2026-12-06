<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ApplyForMembershipAction;
use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Exceptions\AlreadyMemberException;
use AIArmada\Membership\Exceptions\PendingApplicationConflictException;
use AIArmada\Membership\Exceptions\PendingInvitationConflictException;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    $this->subject = TestSubject::query()->create(['name' => 'Conflict Subject']);
    $this->user = User::query()->create(['name' => 'Applicant', 'email' => 'claimant@example.com', 'password' => 'secret']);
    $this->user->forceFill(['email_verified_at' => now()])->save();
    $this->inviter = User::query()->create(['name' => 'Inviter', 'email' => 'inviter@example.com', 'password' => 'secret']);
});

it('rejects a claim when a live invitation already exists', function (): void {
    InviteMemberAction::run($this->subject, $this->user->email, MemberRole::Viewer, $this->inviter);

    expect(fn () => ApplyForMembershipAction::run($this->subject, $this->user, 'Claim'))
        ->toThrow(PendingInvitationConflictException::class)
        ->and(MembershipApplication::query()->count())->toBe(0);
});

it('rejects an invitation when a claim already exists for the verified recipient', function (): void {
    ApplyForMembershipAction::run($this->subject, $this->user, 'Claim');

    expect(fn () => InviteMemberAction::run($this->subject, $this->user->email, MemberRole::Viewer, $this->inviter))
        ->toThrow(PendingApplicationConflictException::class)
        ->and(MembershipInvitation::query()->count())->toBe(0);
});

it('rejects both request paths for an existing member', function (): void {
    AddMemberAction::run($this->subject, $this->user, MemberRole::Viewer);

    expect(fn () => ApplyForMembershipAction::run($this->subject, $this->user, 'Claim'))
        ->toThrow(AlreadyMemberException::class)
        ->and(fn () => InviteMemberAction::run($this->subject, $this->user->email, MemberRole::Viewer, $this->inviter))
        ->toThrow(AlreadyMemberException::class);
});

it('allows a claim after an invitation expires', function (): void {
    $invite = InviteMemberAction::run($this->subject, $this->user->email, MemberRole::Viewer, $this->inviter, now()->addMinute());
    $this->travel(2)->minutes();

    expect(ApplyForMembershipAction::run($this->subject, $this->user, 'Claim'))->toBeInstanceOf(MembershipApplication::class)
        ->and($invite->fresh()->isExpired())->toBeTrue();
});

it('enforces role independent pending invitation uniqueness in the database', function (): void {
    $invite = InviteMemberAction::run($this->subject, $this->user->email, MemberRole::Viewer, $this->inviter);

    expect(fn () => DB::transaction(fn () => $this->withMembershipOwner(fn () => $this->createInvitation([
        'subject_type' => $invite->subject_type,
        'subject_id' => $invite->subject_id,
        'channel' => $invite->channel,
        'recipient' => $invite->recipient,
        'role' => MemberRole::Admin->spatieRoleName(),
        'invited_by' => $this->inviter->getKey(),
    ]))))->toThrow(UniqueConstraintViolationException::class);

    expect($invite->fresh()->status)->toBe(InvitationStatus::Pending);
});
