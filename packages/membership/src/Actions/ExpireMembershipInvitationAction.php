<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\MembershipInvitationModel;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class ExpireMembershipInvitationAction
{
    use AsAction;

    public function __construct(
        private MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipInvitation $invitation): bool
    {
        return MembershipInvitationModel::make()->getConnection()->transaction(function () use ($invitation): bool {
            $locked = $this->guard->findInvitationOrFail((string) $invitation->getKey(), lockForUpdate: true);

            if ($locked->status !== InvitationStatus::Pending || ! $locked->isExpired()) {
                return false;
            }

            if (! $locked->transitionStatusTo(InvitationStatus::Expired)->save()) {
                throw new RuntimeException('Membership invitation expiry was cancelled.');
            }

            return true;
        });
    }
}
