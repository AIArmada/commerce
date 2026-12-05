<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Data\InvitationDeliveryData;
use AIArmada\Membership\Data\InvitationSentData;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Events\MembershipInvitationSent;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\InvitationChannelManager;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class InviteMemberAction
{
    use AsAction;

    public function __construct(
        private readonly InvitationChannelManager $channels,
        private readonly MembershipSubjectGuard $subjectGuard,
    ) {}

    public function handle(
        Model | LockedMembershipSubject $subject,
        string $recipient,
        MemberRole $role,
        Model $inviter,
        ?CarbonInterface $expiresAt = null,
        ?string $channel = null,
    ): MembershipInvitation {
        MembershipUserModel::assertPersisted($inviter);

        if ($role === MemberRole::Owner) {
            throw new InvalidArgumentException('Ownership invitations are not allowed through the standard flow.');
        }

        $channelName = $channel ?? $this->channels->defaultChannelName();
        $channelDriver = $this->channels->channel($channelName);
        $recipient = $channelDriver->normalize($recipient);

        if (mb_trim($recipient) === '' || mb_strlen($recipient) > 255) {
            throw new InvalidArgumentException('The normalized invitation recipient must contain 1 to 255 characters.');
        }

        $tokenLength = max(32, (int) config('membership.invitations.token_length', 64));

        $deadline = $expiresAt === null
            ? CarbonImmutable::now()->addDays((int) config('membership.invitations.default_expiry_days', 14))
            : CarbonImmutable::createFromInterface($expiresAt);

        if ($deadline->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw new InvalidArgumentException('The invitation expiry must be in the future.');
        }

        return LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($channelDriver, $channelName, $deadline, $inviter, $recipient, $role, $tokenLength): MembershipInvitation {
            $subject = $locked->subject();
            $this->subjectGuard->validate($subject);

            if ((new MembershipInvitation)->getConnection() !== $subject->getConnection()) {
                throw new InvalidArgumentException('Membership invitations and their subject must share a database connection.');
            }

            $existing = null;

            foreach ($this->pendingInvitationQuery($subject, $channelName, $recipient, $role)
                ->orderBy('id')
                ->lockForUpdate()
                ->get() as $candidate) {
                if ($candidate->channel !== $channelName || $candidate->recipient !== $recipient) {
                    continue;
                }

                if ($candidate->isExpired()) {
                    if (! $candidate->transitionStatusTo(InvitationStatus::Expired)->save()) {
                        throw new RuntimeException('Membership invitation expiry was cancelled.');
                    }

                    continue;
                }

                $existing ??= $candidate;
            }

            if ($existing !== null) {
                return $existing;
            }

            if ($deadline->lessThanOrEqualTo(CarbonImmutable::now())) {
                throw new InvalidArgumentException('The invitation expiry must be in the future.');
            }

            $token = Str::random($tokenLength);
            $invitation = new MembershipInvitation;
            $invitation->fill([
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'channel' => $channelName,
                'recipient' => $recipient,
                'role' => $role->spatieRoleName(),
                'invited_by' => $inviter->getKey(),
            ]);
            $invitation->issue($token, $deadline);
            if (! $invitation->save()) {
                throw new RuntimeException('Membership invitation save was cancelled.');
            }

            $delivery = new InvitationDeliveryData(
                invitationId: (string) $invitation->getKey(),
                channel: $channelName,
                recipient: $recipient,
                subjectType: (string) $invitation->subject_type,
                subjectId: (string) $invitation->subject_id,
                role: (string) $invitation->role,
                token: $token,
                expiresAt: $invitation->expires_at,
            );

            $subject->getConnection()->afterCommit(static function () use ($channelDriver, $delivery): void {
                $channelDriver->deliver($delivery);
                MembershipInvitationSent::dispatch(new InvitationSentData(
                    invitationId: $delivery->invitationId,
                    channel: $delivery->channel,
                    recipient: $delivery->recipient,
                    subjectType: $delivery->subjectType,
                    subjectId: $delivery->subjectId,
                    role: $delivery->role,
                    expiresAt: $delivery->expiresAt,
                ));
            });

            return $invitation;
        });
    }

    /**
     * @return Builder<MembershipInvitation>
     */
    private function pendingInvitationQuery(Model $subject, string $channel, string $recipient, MemberRole $role): Builder
    {
        return MembershipInvitation::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('channel', $channel)
            ->where('recipient', $recipient)
            ->where('role', $role->spatieRoleName())
            ->where('status', InvitationStatus::Pending);
    }
}
