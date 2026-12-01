<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Illuminate\Support\Facades\DB;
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
        return DB::transaction(function () use ($invitation): bool {
            $guarded = $this->guard->findInvitationOrFail((string) $invitation->getKey());

            $locked = MembershipInvitation::query()
                ->whereKey($guarded->getKey())
                ->lockForUpdate()
                ->firstOrFail();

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
