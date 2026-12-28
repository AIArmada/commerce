<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Queries\MembershipIdentityMapper;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class TransferOwnershipAction
{
    use AsAction;

    public function __construct(
        private MembershipMembersQuery $members,
        private MembershipSubjectGuard $guard,
        private SyncMembershipRolesAction $roleSync,
    ) {}

    public function handle(Model | LockedMembershipSubject $subject, Model $currentOwner, Model $newOwner): Model
    {
        return LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($currentOwner, $newOwner): Model {
            $subject = $locked->subject();
            $this->guard->validate($subject);
            $this->members->relationForMember($subject, $currentOwner);
            $this->members->relationForMember($subject, $newOwner);
            $owners = $this->members->relation($subject)
                ->wherePivot('role', MemberRole::Owner->spatieRoleName())
                ->lockForUpdate()
                ->get();

            if ($owners->count() !== 1) {
                throw new RuntimeException('Membership ownership invariant violated: exactly one owner must exist.');
            }

            $owner = $owners->first();
            if (! $owner instanceof Model || ! $owner->is($currentOwner)) {
                throw new AuthorizationException('Only the current owner can transfer ownership.');
            }

            if ($owner->is($newOwner)) {
                return $subject;
            }

            $target = $this->members->relationForMember($subject, $newOwner)
                ->whereKey($newOwner->getKey())
                ->lockForUpdate()
                ->first();

            if (! $target instanceof Model) {
                throw new RuntimeException('The new owner must already be a member.');
            }

            $targetRole = MemberRole::fromSpatieRoleName((string) $this->members->role($target));
            if ($targetRole === null || $targetRole === MemberRole::Owner) {
                throw new RuntimeException('The new owner has an invalid membership role.');
            }

            $relation = $this->members->relation($subject);
            if ($relation->updateExistingPivot($owner->getKey(), ['role' => MemberRole::Admin->spatieRoleName()]) !== 1
                || $relation->updateExistingPivot($target->getKey(), ['role' => MemberRole::Owner->spatieRoleName()]) !== 1) {
                throw new RuntimeException('Ownership transfer did not update both membership records.');
            }

            if ($relation->getPivotClass() !== Pivot::class) {
                $persistedRoles = $relation->newPivotQuery()
                    ->whereIn($relation->getRelatedPivotKeyName(), [$owner->getKey(), $target->getKey()])
                    ->pluck('role', $relation->getRelatedPivotKeyName());

                if ((string) ($persistedRoles[(string) $owner->getKey()] ?? '') !== MemberRole::Admin->spatieRoleName()
                    || (string) ($persistedRoles[(string) $target->getKey()] ?? '') !== MemberRole::Owner->spatieRoleName()) {
                    throw new RuntimeException('Ownership transfer did not update both membership records.');
                }
            }

            $this->roleSync->revokeFromUser($subject, $owner, MemberRole::Owner);
            $this->roleSync->assignToUser($subject, $owner, MemberRole::Admin);
            $this->roleSync->revokeFromUser($subject, $target, $targetRole);
            $this->roleSync->assignToUser($subject, $target, MemberRole::Owner);

            if (app()->bound(MembershipHook::class)) {
                $subjectIdentity = MembershipIdentityMapper::fromModel($subject);
                $oldOwner = MembershipIdentityMapper::fromModel($owner);
                $incomingOwner = MembershipIdentityMapper::fromModel($target);
                $subject->getConnection()->afterCommit(static function () use ($subjectIdentity, $oldOwner, $incomingOwner, $targetRole): void {
                    $hook = app(MembershipHook::class);
                    $hook->onMemberRoleChanged($subjectIdentity, $oldOwner, MemberRole::Owner->value, MemberRole::Admin->value);
                    $hook->onMemberRoleChanged($subjectIdentity, $incomingOwner, $targetRole->value, MemberRole::Owner->value);
                });
            }

            return $subject;
        });
    }
}
