<?php

declare(strict_types=1);

namespace AIArmada\Membership\Support;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\Membership\Data\InvitationActorData;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Drivers\EmailInvitationRecipientVerifier;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Exceptions\AlreadyMemberException;
use AIArmada\Membership\Exceptions\PendingApplicationConflictException;
use AIArmada\Membership\Exceptions\PendingInvitationConflictException;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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
        $actorColumns = $this->actorColumns($related);

        if ($this->usesIndexedEmailLookup($channel)) {
            $this->assertNoIndexedEmailMember($relation, $channel, $recipient);
            $this->assertNoIndexedEmailApplication($subject, $channel, $recipient);

            return;
        }

        foreach ($relation->getQuery()->select($actorColumns)->lazyById(200, $related->getQualifiedKeyName(), $related->getKeyName()) as $member) {
            if ($this->matches($member, $channel, $recipient)) {
                throw new AlreadyMemberException('The recipient is already a member.');
            }
        }

        foreach (MembershipApplicationModel::make()->newQuery()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('status', ApplicationStatus::Pending)
            ->with(['applicant' => static fn ($query) => $query->select($actorColumns)])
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

        $actor = InvitationActorSnapshot::fromUser($user);
        $emailLookup = $this->usesIndexedEmailLookup(EmailInvitationChannel::CHANNEL);
        $invitationQuery = MembershipInvitationModel::make()->newQuery()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('status', InvitationStatus::Pending);

        if ($emailLookup) {
            if ($actor->emailVerified && $actor->email !== null) {
                $email = mb_strtolower(mb_trim($actor->email));

                $emailInvitationExists = (clone $invitationQuery)
                    ->where('channel', EmailInvitationChannel::CHANNEL)
                    ->where('recipient', $email)
                    ->where(static function (Builder $query): void {
                        $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    })
                    ->exists();

                if ($emailInvitationExists) {
                    throw new PendingInvitationConflictException('A pending membership invitation exists for this applicant.');
                }
            }

            $invitationQuery->where('channel', '!=', EmailInvitationChannel::CHANNEL);
        }

        foreach ($invitationQuery
            ->select(['id', 'channel', 'recipient', 'status', 'expires_at'])
            ->lazyById(200) as $invitation) {
            if ($invitation->isValid() && $this->matchesActor($actor, (string) $invitation->channel, (string) $invitation->recipient)) {
                throw new PendingInvitationConflictException('A pending membership invitation exists for this applicant.');
            }
        }
    }

    private function assertNoIndexedEmailMember(BelongsToMany $relation, string $channel, string $recipient): void
    {
        $related = $relation->getRelated();
        $emailExpression = new IdentifierExpression('lower(trim(%s)) = ?', [$related->qualifyColumn('email')]);

        $members = $relation->getQuery()
            ->whereRaw($emailExpression, [$recipient])
            ->select($this->actorColumns($related))
            ->get();

        foreach ($members as $member) {
            if ($this->matchesActor(InvitationActorSnapshot::fromUser($member), $channel, $recipient)) {
                throw new AlreadyMemberException('The recipient is already a member.');
            }
        }
    }

    private function assertNoIndexedEmailApplication(Model $subject, string $channel, string $recipient): void
    {
        $userModel = MembershipUserModel::resolve();
        $prototype = new $userModel;
        $emailExpression = new IdentifierExpression('lower(trim(%s)) = ?', [$prototype->qualifyColumn('email')]);

        $candidates = $prototype->newQuery()
            ->whereRaw($emailExpression, [$recipient])
            ->get($this->actorColumns($prototype));

        $applicantIds = [];

        foreach ($candidates as $candidate) {
            if ($this->matchesActor(InvitationActorSnapshot::fromUser($candidate), $channel, $recipient)) {
                $applicantIds[] = (string) $candidate->getKey();
            }
        }

        if ($applicantIds === []) {
            return;
        }

        $exists = MembershipApplicationModel::make()->newQuery()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('status', ApplicationStatus::Pending)
            ->whereIn('applicant_id', $applicantIds)
            ->exists();

        if ($exists) {
            throw new PendingApplicationConflictException('A pending membership application exists for this recipient.');
        }
    }

    private function usesIndexedEmailLookup(string $channel): bool
    {
        return $channel === EmailInvitationChannel::CHANNEL
            && $this->channels->verifier($channel) instanceof EmailInvitationRecipientVerifier;
    }

    /**
     * @return list<string>
     */
    private function actorColumns(Model $model): array
    {
        $columns = [
            $model->qualifyColumn($model->getKeyName()),
            $model->qualifyColumn('email'),
        ];

        if ($model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'email_verified_at')) {
            $columns[] = $model->qualifyColumn('email_verified_at');
        }

        return $columns;
    }

    private function matches(Model $user, string $channel, string $recipient): bool
    {
        return $this->matchesActor(InvitationActorSnapshot::fromUser($user), $channel, $recipient);
    }

    private function matchesActor(InvitationActorData $actor, string $channel, string $recipient): bool
    {
        return $this->channels->verifyRecipient($channel, $recipient, $actor);
    }

    private function assertConnections(Model $subject): void
    {
        if (MembershipApplicationModel::make()->getConnection() !== $subject->getConnection()
            || MembershipInvitationModel::make()->getConnection() !== $subject->getConnection()) {
            throw new RuntimeException('Membership requests and their subject must share a database connection.');
        }
    }
}
