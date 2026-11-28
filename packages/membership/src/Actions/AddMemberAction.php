<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Contracts\MembershipMutationGuard;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Persistence\MembershipUniqueViolation;
use AIArmada\Membership\Queries\MembershipIdentityMapper;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
     * Pivot id-column presence by connection and table. Pivot schemas are
     * deploy-time constants, so this never varies within a worker lifecycle.
     *
     * @var array<string, bool>
     */
    private static array $pivotIdColumnCache = [];

    public function handle(Model $subject, Model $user, MemberRole $role): void
    {
        $this->subjectGuard->validate($subject);

        DB::transaction(function () use ($subject, $user, $role): void {
            $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();

            $existingMember = $this->members->find($subject, $user);

            $this->persist($subject, $user, $role, $existingMember);
        });

        if (app()->bound(MembershipHook::class)) {
            $this->notifyAdded($subject, $user, $role);
        }
    }

    public function changeExistingRole(Model $subject, Model $user, MemberRole $role): void
    {
        $this->subjectGuard->validate($subject);

        $oldRole = DB::transaction(function () use ($subject, $user, $role): ?MemberRole {
            $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();

            $member = $this->members->find($subject, $user);

            if ($member === null) {
                throw new RuntimeException('Cannot change the role of a non-member.');
            }

            $oldRole = MemberRole::fromSpatieRoleName((string) $this->members->role($member));

            if ($subject instanceof MembershipMutationGuard) {
                $subject->assertMemberRoleCanChange(MembershipIdentityMapper::fromModel($member), $role->value, $oldRole?->value);
            }

            $this->persist($subject, $user, $role, $member);

            return $oldRole;
        });

        if ($oldRole !== null && $oldRole !== $role && app()->bound(MembershipHook::class)) {
            $subjectIdentity = MembershipIdentityMapper::fromModel($subject);
            $userIdentity = MembershipIdentityMapper::fromModel($user);

            DB::afterCommit(static function () use ($subjectIdentity, $userIdentity, $oldRole, $role): void {
                app(MembershipHook::class)->onMemberRoleChanged(
                    $subjectIdentity,
                    $userIdentity,
                    $oldRole->value,
                    $role->value,
                );
            });
        }
    }

    public static function flushPivotIdColumnCache(): void
    {
        self::$pivotIdColumnCache = [];
    }

    private function persist(Model $subject, Model $user, MemberRole $role, ?Model $existingMember): void
    {
        $relation = $this->members->relationForMember($subject, $user);

        if ($existingMember !== null && ! $existingMember->is($user)) {
            throw new InvalidArgumentException('The resolved membership does not match the requested user.');
        }

        $existingRole = $this->members->role($existingMember);
        $membershipTable = $this->membershipTable($subject);

        try {
            DB::transaction(function () use ($existingMember, $existingRole, $membershipTable, $relation, $role, $subject, $user): void {
                if ($subject instanceof MembershipMutationGuard) {
                    $subject->assertMemberCanBeAdded(MembershipIdentityMapper::fromModel($user), $role->value, MemberRole::fromSpatieRoleName((string) $existingRole)?->value);
                }

                $pivotData = [
                    'role' => $role->spatieRoleName(),
                ];

                if ($existingMember === null) {
                    $pivotData['joined_at'] = CarbonImmutable::now();

                    if ($this->pivotHasIdColumn($subject, $membershipTable)) {
                        $pivotData['id'] = (string) Str::uuid();
                    }
                }

                $relation->syncWithoutDetaching([
                    $user->getKey() => $pivotData,
                ]);

                $oldRole = is_string($existingRole)
                    ? MemberRole::fromSpatieRoleName($existingRole)
                    : null;

                if ($oldRole !== null && $oldRole !== $role) {
                    $this->roleSync->revokeFromUser($subject, $user, $oldRole);
                }

                $this->roleSync->assignToUser($subject, $user, $role);
            });
        } catch (QueryException $exception) {
            if (! $this->isMembershipUniquenessViolation($exception, $membershipTable)) {
                throw $exception;
            }

            throw new AuthorizationException('The membership already exists or was created concurrently.');
        }
    }

    private function notifyAdded(Model $subject, Model $user, MemberRole $role): void
    {
        $subjectIdentity = MembershipIdentityMapper::fromModel($subject);
        $userIdentity = MembershipIdentityMapper::fromModel($user);

        DB::afterCommit(static function () use ($subjectIdentity, $userIdentity, $role): void {
            app(MembershipHook::class)->onMemberAdded($subjectIdentity, $userIdentity, $role->value);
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
        $message = mb_strtolower($exception->getMessage());

        return MembershipUniqueViolation::matches($exception)
            && (str_contains($message, mb_strtolower($membershipTable))
                || str_contains($message, 'organization_id') && str_contains($message, 'user_id'));
    }
}
