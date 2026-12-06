<?php

declare(strict_types=1);

namespace AIArmada\Membership\Queries;

use AIArmada\Membership\Data\MembershipIdentity;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\InvitationChannelManager;
use AIArmada\Membership\Support\MembershipInvitationModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class MembershipInvitationsQuery
{
    public function __construct(private InvitationChannelManager $channels) {}

    public function find(string $id): ?MembershipInvitation
    {
        return Str::isUuid($id) ? $this->query()->whereKey($id)->first() : null;
    }

    public function findByToken(string $token): ?MembershipInvitation
    {
        if (mb_trim($token) === '') {
            return null;
        }

        return $this->query()->where('token', MembershipInvitation::tokenForStorage($token))->first();
    }

    /** @return list<MembershipInvitation> */
    public function pendingForSubject(MembershipIdentity $subject): array
    {
        if (! Str::isUuid($subject->id)) {
            return [];
        }

        return array_values($this->pendingQuery($subject)->latest('created_at')->orderByDesc('id')->get()->all());
    }

    /** @return list<MembershipInvitation> */
    public function recentForSubject(MembershipIdentity $subject, int $limit = 20): array
    {
        if (! Str::isUuid($subject->id)) {
            return [];
        }

        return array_values($this->subjectQuery($subject)
            ->latest('created_at')->orderByDesc('id')->limit(max(0, min(100, $limit)))->get()->all());
    }

    public function pendingExistsForRecipient(MembershipIdentity $subject, string $channel, string $recipient): bool
    {
        if (! Str::isUuid($subject->id)) {
            return false;
        }

        try {
            $normalized = $this->channels->channel($channel)->normalize($recipient);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $this->pendingQuery($subject)->where('channel', $channel)->where('recipient', $normalized)->exists();
    }

    /** @return Builder<MembershipInvitation> */
    private function query(): Builder
    {
        return MembershipInvitationModel::resolve()::query()->forOwner();
    }

    /** @return Builder<MembershipInvitation> */
    private function subjectQuery(MembershipIdentity $subject): Builder
    {
        return $this->query()->where('subject_type', $subject->type)->where('subject_id', $subject->id);
    }

    /** @return Builder<MembershipInvitation> */
    private function pendingQuery(MembershipIdentity $subject): Builder
    {
        return $this->subjectQuery($subject)
            ->where('status', InvitationStatus::Pending)
            ->where(static fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
