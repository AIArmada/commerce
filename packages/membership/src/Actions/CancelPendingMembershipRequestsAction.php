<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Support\MembershipApplicationModel;
use AIArmada\Membership\Support\MembershipInvitationModel;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

final readonly class CancelPendingMembershipRequestsAction
{
    public function __construct(private MembershipSubjectGuard $guard) {}

    public function handle(Model $subject): void
    {
        $connection = $subject->getConnection();

        $connection->transaction(function () use ($subject, $connection): void {
            $locked = $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
            $this->guard->validate($locked);

            $this->cancelChildren($locked, $connection->getName());
        });
    }

    private function cancelChildren(Model $subject, ?string $connection): void
    {
        $now = CarbonImmutable::now();

        MembershipApplicationModel::resolve()::on($connection)->whereMorphedTo('subject', $subject)
            ->withoutGlobalScope(OwnerScope::class)
            ->where('status', ApplicationStatus::Pending->value)
            ->update([
                'status' => ApplicationStatus::Cancelled->value,
                'cancelled_at' => $now,
            ]);

        MembershipInvitationModel::resolve()::on($connection)->whereMorphedTo('subject', $subject)
            ->withoutGlobalScope(OwnerScope::class)
            ->where('status', InvitationStatus::Pending->value)
            ->update([
                'status' => InvitationStatus::Revoked->value,
                'revoked_at' => $now,
                'last_state_change_at' => $now,
            ]);
    }
}
