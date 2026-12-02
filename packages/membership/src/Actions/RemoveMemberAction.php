<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Contracts\MembershipMutationGuard;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Queries\MembershipIdentityMapper;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class RemoveMemberAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipMembersQuery $members,
        private readonly MembershipSubjectGuard $subjectGuard,
        private readonly SyncMembershipRolesAction $roleSync,
    ) {}

    public function handle(Model | LockedMembershipSubject $subject, Model $user, bool $protectOwner = false): void
    {
        LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($user, $protectOwner): void {
            $subject = $locked->subject();
            $this->subjectGuard->validate($subject);
            $member = $this->members->find($subject, $user);

            if ($member === null) {
                if ($protectOwner) {
                    throw new AuthorizationException('Membership not found.');
                }

                return;
            }

            $role = MemberRole::fromSpatieRoleName((string) $this->members->role($member));

            if ($protectOwner && ($role === null || $role === MemberRole::Owner)) {
                throw new AuthorizationException('Protected membership role.');
            }

            if ($subject instanceof MembershipMutationGuard) {
                $subject->assertMemberCanBeRemoved(MembershipIdentityMapper::fromModel($member), $role?->value);
            }

            if ($this->members->relationForMember($subject, $user)->detach($user->getKey()) !== 1) {
                throw new RuntimeException('Membership removal was cancelled.');
            }

            if ($role !== null) {
                $this->roleSync->revokeFromUser($subject, $user, $role);
            }

            if (app()->bound(MembershipHook::class)) {
                $subjectIdentity = MembershipIdentityMapper::fromModel($subject);
                $userIdentity = MembershipIdentityMapper::fromModel($user);

                $subject->getConnection()->afterCommit(static function () use ($subjectIdentity, $userIdentity, $role): void {
                    app(MembershipHook::class)->onMemberRemoved($subjectIdentity, $userIdentity, $role?->value);
                });
            }
        });
    }
}
