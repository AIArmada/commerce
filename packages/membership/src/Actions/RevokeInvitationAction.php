<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class RevokeInvitationAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipInvitation $invitation, Model $actor): void
    {
        MembershipUserModel::assertPersisted($actor);

        DB::transaction(function () use ($actor, $invitation): void {
            $guardedInvitation = $this->guard->findInvitationOrFail((string) $invitation->getKey());

            $lockedInvitation = MembershipInvitation::query()
                ->lockForUpdate()
                ->whereKey($guardedInvitation->getKey())
                ->firstOrFail();

            if (! $lockedInvitation->transitionStatusTo(InvitationStatus::Revoked, $actor)->save()) {
                throw new RuntimeException('Membership invitation revocation was cancelled.');
            }
        });
    }
}
