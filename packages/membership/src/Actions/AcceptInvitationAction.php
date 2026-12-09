<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Events\MembershipInvitationAccepted;
use AIArmada\Membership\Exceptions\InvalidInvitationException;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\InvitationActorSnapshot;
use AIArmada\Membership\Support\InvitationChannelManager;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class AcceptInvitationAction
{
    use AsAction;

    public function __construct(
        private InvitationChannelManager $channels,
        private MembershipSubjectGuard $guard,
        private MembershipMembersQuery $members,
    ) {}

    public function handle(MembershipInvitation $invitation, Model $user, string $token): void
    {
        MembershipUserModel::assertPersisted($user);

        $guardedInvitation = $this->guard->findInvitationOrFail((string) $invitation->getKey());
        $subject = $guardedInvitation->subject;

        if (! $subject instanceof Model) {
            throw new InvalidInvitationException('Cannot accept an invitation whose subject no longer exists.');
        }

        LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($guardedInvitation, $token, $user): void {
            $lockedSubject = $locked->subject();
            $this->guard->validate($lockedSubject);

            if ($guardedInvitation->getConnection() !== $lockedSubject->getConnection()) {
                throw new RuntimeException('Membership invitations and their subject must share a database connection.');
            }

            $lockedInvitation = $this->guard->findInvitationOrFail((string) $guardedInvitation->getKey(), lockForUpdate: true);

            if ($lockedInvitation->getRawOriginal('subject_type') !== $lockedSubject->getMorphClass() || (string) $lockedInvitation->subject_id !== (string) $lockedSubject->getKey()) {
                throw new InvalidInvitationException('Membership request subject changed during processing.');
            }

            if (! $lockedInvitation->isValid()) {
                throw new InvalidInvitationException('Invitation is no longer valid.');
            }

            if (mb_trim($token) === '' || ! $lockedInvitation->matchesToken($token)) {
                throw new InvalidInvitationException('Invitation token is invalid.');
            }

            if ($user->getConnection() !== $lockedSubject->getConnection()) {
                throw new RuntimeException('Membership invitees and their subject must share a database connection.');
            }

            $user = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $actor = InvitationActorSnapshot::fromUser($user);

            if (! $this->channels->verifyRecipient((string) $lockedInvitation->channel, (string) $lockedInvitation->recipient, $actor)) {
                throw new InvalidInvitationException('Invitation recipient identity could not be verified.');
            }

            $role = MemberRole::fromSpatieRoleName($lockedInvitation->role);

            if ($role === null) {
                throw new InvalidInvitationException('Invitation contains an invalid membership role.');
            }

            if ($role === MemberRole::Owner) {
                throw new InvalidInvitationException('Ownership invitations cannot be accepted through the standard flow.');
            }

            if ($this->members->find($lockedSubject, $user) !== null) {
                throw new InvalidInvitationException('The invitation recipient is already a member.');
            }

            if (! $lockedInvitation->transitionStatusTo(InvitationStatus::Accepted, $user)->save()) {
                throw new RuntimeException('Membership invitation acceptance was cancelled.');
            }

            AddMemberAction::make()->handle($locked, $user, $role, requireNew: true);

            $lockedSubject->getConnection()->afterCommit(static function () use ($lockedInvitation): void {
                MembershipInvitationAccepted::dispatch($lockedInvitation);
            });
        });
    }
}
