<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Contracts\MembershipMutationGuard;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Services\MembershipRoleSyncService;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final class RemoveMemberAction
{
    use AsAction;

    public function handle(Model $subject, Model $user): void
    {
        app(MembershipSubjectGuard::class)->validate($subject);

        DB::transaction(function () use ($subject, $user): void {
            $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
            $this->handleLocked($subject, $user);
        });
    }

    public function handleLocked(Model $subject, Model $user, ?Model $existingMember = null): bool
    {
        if ($subject->getConnection()->transactionLevel() === 0) {
            $this->handle($subject, $user);

            return true;
        }

        app(MembershipSubjectGuard::class)->validate($subject);

        /** @phpstan-ignore method.notFound */
        $member = $existingMember ?? $subject->members()->whereKey($user->getKey())->first();

        if ($member === null) {
            return false;
        }

        /** @phpstan-ignore property.notFound */
        $role = MemberRole::fromSpatieRoleName((string) $member->pivot?->role);

        if ($subject instanceof MembershipMutationGuard) {
            $subject->assertMemberCanBeRemoved($member);
        }

        /** @phpstan-ignore method.notFound */
        $subject->members()->detach($user->getKey());

        if ($role !== null) {
            app(MembershipRoleSyncService::class)->revokeFromUser($subject, $user, $role);
        }

        DB::afterCommit(static function () use ($subject, $user, $role): void {
            if (app()->bound(MembershipHook::class)) {
                app(MembershipHook::class)->onMemberRemoved($subject, $user, $role);
            }
        });

        return true;
    }
}
