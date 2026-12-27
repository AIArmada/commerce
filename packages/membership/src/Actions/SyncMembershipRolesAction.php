<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\Api\RoleRecord;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerContextTeamResolver;
use AIArmada\Membership\Enums\MemberRole;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use Spatie\Permission\Guard;
use Spatie\Permission\PermissionRegistrar;

/**
 * Membership owns the mapped role assignment for a member in a subject scope.
 *
 * Role-definition reconciliation is additive by default: missing mapped roles
 * and permissions are created, while permissions already attached to those
 * roles are retained. Passing $prune = true makes the configured permission
 * list authoritative and removes unconfigured permissions from mapped roles.
 * Neither mode removes roles assigned to users.
 *
 * Member assignment is additive for unrelated user roles. A membership role
 * change or removal revokes only the previous mapped role in the current
 * subject team. Authz cannot distinguish that same mapped role from a direct
 * external grant in the same team, so such a grant is treated as the
 * membership-owned assignment; independent grants must use a different role
 * name. Other team assignments are preserved.
 */
final readonly class SyncMembershipRolesAction
{
    public function __construct(
        private RoleAdministrationApi $administration,
        private PermissionRegistrar $registrar,
    ) {}

    /**
     * @param  class-string<Model>|null  $subjectClass
     */
    public function ensureExists(
        MemberRole $role,
        ?string $teamId = null,
        ?string $subjectClass = null,
        ?string $guardName = null,
        bool $prune = false,
    ): RoleRecord {
        $name = $role->spatieRoleName();
        $guard = $guardName ?? (string) config('auth.defaults.guard', 'web');
        $permissionNames = $role->permissions();

        if ($permissionNames === ['*']) {
            $permissionNames = $this->administration->permissionNames($guard);
        } elseif ($subjectClass !== null) {
            $subject = class_basename($subjectClass);
            $permissionNames = array_map(
                fn (string $p): string => PermissionKey::for($subject, $p),
                $permissionNames,
            );
        }

        return $this->administration->ensureRole($name, $guard, $teamId, $permissionNames, $prune);
    }

    public function syncAll(bool $prune = false): int
    {
        $count = 0;
        $roles = MemberRole::cases();

        foreach ($roles as $role) {
            $role->spatieRoleName();
        }

        $guard = (string) config('auth.defaults.guard', 'web');
        $existingPermissions = $this->administration->permissionNames($guard);

        foreach ($roles as $role) {
            $this->ensureSyncedRole($role, $guard, $existingPermissions, $prune);
            $count++;
        }

        $this->registrar->forgetCachedPermissions();

        return $count;
    }

    /**
     * @param  list<string>  $existingPermissions
     */
    private function ensureSyncedRole(MemberRole $role, string $guard, array $existingPermissions, bool $prune): void
    {
        $name = $role->spatieRoleName();
        $permissionNames = $role->permissions();

        if ($permissionNames === ['*']) {
            $this->administration->ensureRole($name, $guard, null, $existingPermissions, $prune);

            return;
        }

        $resolved = [];

        foreach ($permissionNames as $action) {
            $matches = array_values(array_filter(
                $existingPermissions,
                static function (string $permission) use ($action): bool {
                    if (! PermissionKey::isValid($permission)) {
                        return false;
                    }

                    $segments = explode(PermissionKey::SEPARATOR, $permission);

                    return implode(PermissionKey::SEPARATOR, array_slice($segments, 1)) === $action;
                },
            ));

            if ($matches === []) {
                $matches = [PermissionKey::for('*', $action)];
            }

            $resolved = [...$resolved, ...$matches];
        }

        $this->administration->ensureRole($name, $guard, null, array_values(array_unique($resolved)), $prune);
    }

    public function assignToUser(Model $subject, Model $user, MemberRole $role): void
    {
        $this->inSubjectTeam($subject, true, function (int | string | null $teamId) use ($role, $subject, $user): void {
            $spatieRole = $this->ensureExists(
                role: $role,
                teamId: $teamId === null ? null : (string) $teamId,
                subjectClass: $subject::class,
                guardName: Guard::getDefaultName($user),
            );

            $this->administration->assignRole($this->reference($user), $spatieRole->id);
        });
    }

    public function revokeFromUser(Model $subject, Model $user, MemberRole $role): void
    {
        $this->inSubjectTeam($subject, false, function () use ($role, $user): void {
            $this->administration->revokeRole($this->reference($user), $role->spatieRoleName());
        });
    }

    private function reference(Model $record): RecordReference
    {
        $reference = EloquentRecordReference::fromModel($record);

        if ($reference === null) {
            throw new LogicException('A persisted record is required.');
        }

        return $reference;
    }

    /**
     * Run a member role mutation with the authz team resolver pointed at the
     * subject, restoring the previous resolver state even when the mutation
     * fails.
     *
     * @param  Closure(int|string|null): void  $callback
     */
    private function inSubjectTeam(Model $subject, bool $createScope, Closure $callback): void
    {
        $teamId = $this->subjectTeamId($subject, $createScope);

        if ($teamId === null && config('membership.features.team_scoped_roles', true)) {
            return;
        }

        $teamResolver = config('permission.team_resolver');

        if (is_string($teamResolver) && is_a($teamResolver, OwnerContextTeamResolver::class, true)) {
            OwnerContext::withOwner($teamId === null ? null : $subject, function () use ($teamId, $callback): void {
                if (getPermissionsTeamId() !== $teamId && (string) getPermissionsTeamId() !== (string) $teamId) {
                    throw new LogicException('The authz team context does not match the membership subject.');
                }

                $callback($teamId);
            });

            return;
        }

        $previousTeamId = getPermissionsTeamId();

        try {
            setPermissionsTeamId($teamId);

            if (getPermissionsTeamId() !== $teamId && (string) getPermissionsTeamId() !== (string) $teamId) {
                throw new LogicException('The authz team context does not match the membership subject.');
            }

            $callback($teamId);
        } finally {
            setPermissionsTeamId($previousTeamId);
        }
    }

    private function subjectTeamId(Model $subject, bool $createScope): int | string | null
    {
        $teamId = $subject->getKey();

        if (! $subject->exists || $teamId === null || $teamId === '') {
            throw new LogicException('A persisted membership subject is required.');
        }

        if (! config('membership.features.team_scoped_roles', true)) {
            return null;
        }

        if (! is_int($teamId) && ! is_string($teamId)) {
            throw new LogicException('A membership subject must have a non-empty scalar key for team-scoped roles.');
        }

        if (! config('authz.scopes.enabled', false)) {
            return $teamId;
        }

        $reference = $this->reference($subject);
        $scopeId = $createScope
            ? $this->administration->resolveRecordScope($reference)
            : $this->administration->findRecordScope($reference);

        if (! $createScope && $scopeId === null) {
            return null;
        }

        if (! is_string($scopeId) || ! Str::isUuid($scopeId)) {
            throw new LogicException('A persisted managed authorization scope is required.');
        }

        return $scopeId;
    }
}
