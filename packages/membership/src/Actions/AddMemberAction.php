<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Contracts\MembershipMutationGuard;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Persistence\MembershipUniqueViolation;
use AIArmada\Membership\Queries\MembershipIdentityMapper;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class AddMemberAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipMembersQuery $members,
        private readonly MembershipSubjectGuard $subjectGuard,
        private readonly SyncMembershipRolesAction $roleSync,
    ) {}

    /**
     * @var array<string, bool>
     */
    private static array $pivotIdColumnCache = [];

    public function handle(Model | LockedMembershipSubject $subject, Model $user, MemberRole $role, bool $requireNew = false): void
    {
        if ($role === MemberRole::Owner) {
            throw new AuthorizationException('Use initial ownership assignment or ownership transfer.');
        }

        LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($user, $role, $requireNew): void {
            $subject = $locked->subject();
            $this->subjectGuard->validate($subject);
            $existingMember = $this->members->find($subject, $user);

            if ($existingMember === null) {
                if ($subject instanceof MembershipMutationGuard) {
                    $subject->assertMemberCanBeAdded(MembershipIdentityMapper::fromModel($user), $role->value, null);
                }

                $this->persist($subject, $user, $role, null);
                $this->notifyAdded($subject, $user, $role);

                return;
            }

            if ($requireNew) {
                throw new InvalidArgumentException('The membership already exists.');
            }

            $existingRole = MemberRole::fromSpatieRoleName((string) $this->members->role($existingMember));

            if ($existingRole === $role) {
                return;
            }

            if ($existingRole === MemberRole::Owner) {
                throw new AuthorizationException('Transfer ownership before changing the owner role.');
            }

            if (! $subject instanceof MembershipMutationGuard) {
                throw new InvalidArgumentException('Existing members keep their current role; use an authorized role-change path.');
            }

            $subject->assertMemberRoleCanChange(
                MembershipIdentityMapper::fromModel($existingMember),
                $role->value,
                $existingRole?->value,
            );

            $this->persist($subject, $user, $role, $existingMember);

            if ($existingRole !== null) {
                $this->notifyRoleChanged($subject, $user, $existingRole->value, $role);
            }
        });
    }

    public function bootstrapOwner(Model | LockedMembershipSubject $subject, Model $user): void
    {
        LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($user): void {
            $subject = $locked->subject();
            $this->subjectGuard->validate($subject);
            $existingMember = $this->members->find($subject, $user);

            if ($this->members->relation($subject)->wherePivot('role', MemberRole::Owner->spatieRoleName())->exists()) {
                throw new AuthorizationException('Initial ownership assignment requires a subject without an owner.');
            }

            if ($existingMember !== null) {
                throw new AuthorizationException('Initial ownership assignment requires a new member.');
            }

            if ($subject instanceof MembershipMutationGuard) {
                $subject->assertMemberCanBeAdded(MembershipIdentityMapper::fromModel($user), MemberRole::Owner->value, null);
            }

            $this->persist($subject, $user, MemberRole::Owner, null);
            $this->notifyAdded($subject, $user, MemberRole::Owner);
        });
    }

    public function changeExistingRole(Model | LockedMembershipSubject $subject, Model $user, MemberRole $role, bool $protectOwner = false): void
    {
        LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($user, $role, $protectOwner): void {
            $subject = $locked->subject();
            $this->subjectGuard->validate($subject);
            $member = $this->members->find($subject, $user);

            if ($member === null) {
                if ($protectOwner) {
                    throw new AuthorizationException('Membership not found.');
                }

                throw new RuntimeException('Cannot change the role of a non-member.');
            }

            $oldRole = MemberRole::fromSpatieRoleName((string) $this->members->role($member));

            if ($oldRole === MemberRole::Owner || $role === MemberRole::Owner || ($protectOwner && $oldRole === null)) {
                throw new AuthorizationException('Protected membership role.');
            }

            if ($subject instanceof MembershipMutationGuard) {
                $subject->assertMemberRoleCanChange(MembershipIdentityMapper::fromModel($member), $role->value, $oldRole?->value);
            }

            if ($oldRole === $role) {
                return;
            }

            $this->persist($subject, $user, $role, $member);

            if ($oldRole !== null) {
                $this->notifyRoleChanged($subject, $user, $oldRole->value, $role);
            }
        });
    }

    public static function flushPivotIdColumnCache(): void
    {
        self::$pivotIdColumnCache = [];
    }

    private function persist(Model $subject, Model $user, MemberRole $role, ?Model $existingMember): void
    {
        $relation = $this->members->relationForMember($subject, $user);
        $relation->getRelated()->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

        if ($existingMember !== null && ! $existingMember->is($user)) {
            throw new InvalidArgumentException('The resolved membership does not match the requested user.');
        }

        $existingRole = $this->members->role($existingMember);
        $membershipTable = $this->membershipTable($subject);

        try {
            $pivotData = [
                'role' => $role->spatieRoleName(),
            ];

            if ($existingMember === null) {
                $pivotData['joined_at'] = CarbonImmutable::now();

                if ($this->pivotHasIdColumn($subject, $membershipTable)) {
                    $pivotData['id'] = (string) Str::uuid();
                }
            }

            if ($existingMember === null) {
                $relation->attach($user->getKey(), $pivotData);
            } else {
                $relation->updateExistingPivot($user->getKey(), $pivotData);
            }

            if ($relation->getPivotClass() !== Pivot::class
                && $relation->newPivotQuery()->where($relation->getRelatedPivotKeyName(), $user->getKey())->value('role') !== $pivotData['role']) {
                throw new RuntimeException('Membership persistence was cancelled.');
            }

            $oldRole = is_string($existingRole)
                ? MemberRole::fromSpatieRoleName($existingRole)
                : null;

            if ($oldRole !== null && $oldRole !== $role) {
                $this->roleSync->revokeFromUser($subject, $user, $oldRole);
            }

            $this->roleSync->assignToUser($subject, $user, $role);
        } catch (QueryException $exception) {
            if (! $this->isMembershipUniquenessViolation($exception, $membershipTable)) {
                throw $exception;
            }

            throw new AuthorizationException('The membership already exists or was created concurrently.');
        }
    }

    private function notifyAdded(Model $subject, Model $user, MemberRole $role): void
    {
        if (! app()->bound(MembershipHook::class)) {
            return;
        }

        $subjectIdentity = MembershipIdentityMapper::fromModel($subject);
        $userIdentity = MembershipIdentityMapper::fromModel($user);

        $subject->getConnection()->afterCommit(static function () use ($subjectIdentity, $userIdentity, $role): void {
            app(MembershipHook::class)->onMemberAdded($subjectIdentity, $userIdentity, $role->value);
        });
    }

    private function notifyRoleChanged(Model $subject, Model $user, string $oldRole, MemberRole $role): void
    {
        if (! app()->bound(MembershipHook::class)) {
            return;
        }

        $subjectIdentity = MembershipIdentityMapper::fromModel($subject);
        $userIdentity = MembershipIdentityMapper::fromModel($user);

        $subject->getConnection()->afterCommit(static function () use ($subjectIdentity, $userIdentity, $oldRole, $role): void {
            app(MembershipHook::class)->onMemberRoleChanged($subjectIdentity, $userIdentity, $oldRole, $role->value);
        });
    }

    private function pivotHasIdColumn(Model $subject, string $membershipTable): bool
    {
        $key = $subject->getConnection()->getName() . '.' . $subject->getConnection()->getDatabaseName() . '.' . $membershipTable;

        return self::$pivotIdColumnCache[$key] ??= $subject->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($membershipTable, 'id');
    }

    private function membershipTable(Model $subject): string
    {
        if (! method_exists($subject::class, 'membersTable')) {
            throw new InvalidArgumentException('The membership subject must expose a membersTable method.');
        }

        /** @var callable(): string $resolveMembershipTable */
        $resolveMembershipTable = [$subject, 'membersTable'];

        return $resolveMembershipTable();
    }

    private function isMembershipUniquenessViolation(QueryException $exception, string $membershipTable): bool
    {
        $message = MembershipUniqueViolation::detail($exception);

        return MembershipUniqueViolation::matches($exception)
            && (str_contains($message, mb_strtolower($membershipTable))
                || str_contains($message, 'organization_id') && str_contains($message, 'user_id'));
    }
}
