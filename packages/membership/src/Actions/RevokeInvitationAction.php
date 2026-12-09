<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\MembershipInvitationModel;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class RevokeInvitationAction
{
    use AsAction;

    public function __construct(
        private MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipInvitation $invitation, Model $actor): void
    {
        MembershipUserModel::assertPersisted($actor);

        MembershipInvitationModel::make()->getConnection()->transaction(function () use ($actor, $invitation): void {
            $lockedInvitation = $this->guard->findInvitationOrFail((string) $invitation->getKey(), lockForUpdate: true);

            if (! $lockedInvitation->transitionStatusTo(InvitationStatus::Revoked, $actor)->save()) {
                throw new RuntimeException('Membership invitation revocation was cancelled.');
            }
        });
    }
}
