<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Contracts\MembershipMutationGuard;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Queries\MembershipIdentityMapper;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final class RemoveMemberAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipMembersQuery $members,
        private readonly MembershipSubjectGuard $subjectGuard,
        private readonly SyncMembershipRolesAction $roleSync,
    ) {}

    public function handle(Model $subject, Model $user, bool $protectOwner = false): void
    {
        $this->subjectGuard->validate($subject);

        $role = null;
        $removed = DB::transaction(function () use ($subject, $user, $protectOwner, &$role): bool {
            $lockedSubject = $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();

            $member = $this->members->find($lockedSubject, $user);

            if ($member === null) {
                if ($protectOwner) {
                    throw new AuthorizationException('Membership not found.');
                }

                return false;
            }

            $role = MemberRole::fromSpatieRoleName((string) $this->members->role($member));

            if ($protectOwner && ($role === null || $role === MemberRole::Owner)) {
                throw new AuthorizationException('Protected membership role.');
            }

            if ($lockedSubject instanceof MembershipMutationGuard) {
                $lockedSubject->assertMemberCanBeRemoved(MembershipIdentityMapper::fromModel($member), $role?->value);
            }

            $this->members->relation($lockedSubject)->detach($user->getKey());

            if ($role !== null) {
                $this->roleSync->revokeFromUser($subject, $user, $role);
            }

            return true;
        });

        if ($removed && app()->bound(MembershipHook::class)) {
            $subjectIdentity = MembershipIdentityMapper::fromModel($subject);
            $userIdentity = MembershipIdentityMapper::fromModel($user);

            DB::afterCommit(static function () use ($subjectIdentity, $userIdentity, $role): void {
                app(MembershipHook::class)->onMemberRemoved($subjectIdentity, $userIdentity, $role?->value);
            });
        }
    }
}
