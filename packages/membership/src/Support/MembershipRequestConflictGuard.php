<?php

declare(strict_types=1);

namespace AIArmada\Membership\Support;

use AIArmada\Membership\Actions\LockedMembershipSubject;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Exceptions\AlreadyMemberException;
use AIArmada\Membership\Exceptions\PendingApplicationConflictException;
use AIArmada\Membership\Exceptions\PendingInvitationConflictException;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final readonly class MembershipRequestConflictGuard
{
    public function __construct(
        private MembershipMembersQuery $members,
        private InvitationChannelManager $channels,
    ) {}

    public function assertInvitationAvailable(LockedMembershipSubject $locked, string $channel, string $recipient): void
    {
        $subject = $locked->subject();
        $this->assertConnections($subject);
        $relation = $this->members->relation($subject);
        $related = $relation->getRelated();

        foreach ($relation->getQuery()->select($related->qualifyColumn('*'))->lazyById(200, $related->getQualifiedKeyName(), $related->getKeyName()) as $member) {
            if ($this->matches($member, $channel, $recipient)) {
                throw new AlreadyMemberException('The recipient is already a member.');
            }
        }

        foreach (MembershipApplication::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('status', ApplicationStatus::Pending)
            ->with('applicant')
            ->lazyById(200) as $application) {
            $applicant = $application->applicant;

            if ($applicant instanceof Model && $this->matches($applicant, $channel, $recipient)) {
                throw new PendingApplicationConflictException('A pending membership application exists for this recipient.');
            }
        }
    }

    public function assertApplicationAvailable(LockedMembershipSubject $locked, Model $user): void
    {
        $subject = $locked->subject();
        $this->assertConnections($subject);

        if ($this->members->find($subject, $user) !== null) {
            throw new AlreadyMemberException('The applicant is already a member.');
        }

        foreach (MembershipInvitation::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('status', InvitationStatus::Pending)
            ->lazyById(200) as $invitation) {
            if ($invitation->isValid() && $this->matches($user, $invitation->channel, $invitation->recipient)) {
                throw new PendingInvitationConflictException('A pending membership invitation exists for this applicant.');
            }
        }
    }

    private function matches(Model $user, string $channel, string $recipient): bool
    {
        return $this->channels->verifyRecipient($channel, $recipient, InvitationActorSnapshot::fromUser($user));
    }

    private function assertConnections(Model $subject): void
    {
        if ((new MembershipApplication)->getConnection() !== $subject->getConnection()
            || (new MembershipInvitation)->getConnection() !== $subject->getConnection()) {
            throw new RuntimeException('Membership requests and their subject must share a database connection.');
        }
    }
}
