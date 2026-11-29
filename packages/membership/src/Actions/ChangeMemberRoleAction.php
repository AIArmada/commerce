<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Contracts\MembershipMutationGuard;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class ChangeMemberRoleAction
{
    use AsAction;

    public function handle(Model $subject, Model $user, MemberRole $role): void
    {
        app(MembershipSubjectGuard::class)->validate($subject);

        DB::transaction(function () use ($role, $subject, $user): void {
            $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
            $this->handleLocked($subject, $user, $role);
        });
    }

    public function handleLocked(Model $subject, Model $user, MemberRole $role, ?Model $existingMember = null): void
    {
        if ($subject->getConnection()->transactionLevel() === 0) {
            $this->handle($subject, $user, $role);

            return;
        }

        app(MembershipSubjectGuard::class)->validate($subject);

        /** @phpstan-ignore method.notFound */
        $freshMember = $existingMember ?? $subject->members()->whereKey($user->getKey())->first();

        if ($freshMember === null) {
            throw new RuntimeException('Cannot change the role of a non-member.');
        }

        if ($subject instanceof MembershipMutationGuard) {
            $subject->assertMemberRoleCanChange($freshMember, $role);
        }

        /** @phpstan-ignore property.notFound */
        $oldRole = MemberRole::fromSpatieRoleName((string) $freshMember->pivot?->role);

        AddMemberAction::make()->handleLocked($subject, $user, $role, notifyAdded: false, existingMember: $freshMember);

        if ($oldRole !== null && $oldRole !== $role) {
            DB::afterCommit(static function () use ($subject, $user, $oldRole, $role): void {
                if (app()->bound(MembershipHook::class)) {
                    app(MembershipHook::class)->onMemberRoleChanged($subject, $user, $oldRole, $role);
                }
            });
        }
    }
}
