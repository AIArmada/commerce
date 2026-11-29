<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Data\InvitationActorData;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Events\MembershipInvitationAccepted;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\InvitationChannelManager;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class AcceptInvitationAction
{
    use AsAction;

    public function __construct(
        private readonly InvitationChannelManager $channels,
        private readonly MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipInvitation $invitation, Model $user, ?string $token = null): void
    {
        MembershipUserModel::assertPersisted($user);

        $acceptedInvitation = DB::transaction(function () use ($invitation, $token, $user): MembershipInvitation {
            $guardedInvitation = $this->guard->findInvitationOrFail((string) $invitation->getKey());

            $subject = $guardedInvitation->subject;

            if (! $subject instanceof Model) {
                throw new RuntimeException('Cannot accept an invitation whose subject no longer exists.');
            }

            $lockedSubject = $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();

            $lockedInvitation = MembershipInvitation::query()
                ->lockForUpdate()
                ->whereKey($guardedInvitation->getKey())
                ->firstOrFail();

            if ($lockedInvitation->subject_type !== $lockedSubject->getMorphClass() || (string) $lockedInvitation->subject_id !== (string) $lockedSubject->getKey()) {
                throw new RuntimeException('Membership request subject changed during processing.');
            }

            if (! $lockedInvitation->isValid()) {
                throw new RuntimeException('Invitation is no longer valid.');
            }

            if ($token !== null && ! $lockedInvitation->matchesToken($token)) {
                throw new RuntimeException('Invitation token is invalid.');
            }

            $actor = new InvitationActorData(
                id: (string) $user->getKey(),
                email: $this->emailFor($user),
            );

            if (! $this->channels->verifyRecipient((string) $lockedInvitation->channel, (string) $lockedInvitation->recipient, $actor)) {
                throw new RuntimeException('Invitation recipient identity could not be verified.');
            }

            $role = MemberRole::fromSpatieRoleName($lockedInvitation->role);

            if ($role === null) {
                throw new RuntimeException('Invitation contains an invalid membership role.');
            }

            $lockedInvitation->transitionTo(InvitationStatus::Accepted, $user)->save();

            AddMemberAction::make()->handle(
                $lockedSubject,
                $user,
                $role,
                lockSubject: false,
            );

            return $lockedInvitation;
        });

        DB::afterCommit(static function () use ($acceptedInvitation): void {
            MembershipInvitationAccepted::dispatch($acceptedInvitation);
        });
    }

    private function emailFor(Model $user): ?string
    {
        $email = method_exists($user, 'getEmailForVerification')
            ? $user->getEmailForVerification()
            : $user->getAttribute('email');

        return is_string($email) ? $email : null;
    }
}
