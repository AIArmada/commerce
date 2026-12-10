<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\Exceptions\RoleAlreadyExists;
use Spatie\Permission\PermissionRegistrar;

final readonly class SaveRoleDefinition
{
    public function __construct(private PermissionRegistrar $registrar, private SyncRolePermissions $permissions) {}

    /** @param list<string> $permissionNames */
    public function execute(?string $id, string $name, string $guard, string | int | null $scope, array $permissionNames): Role
    {
        $name = mb_trim($name);

        if ($name === '' || mb_strlen($name) > 255 || ! in_array($guard, (array) config('authz.guards', ['web']), true)) {
            throw new InvalidArgumentException('A valid role name and configured guard are required.');
        }

        if (! $this->registrar->teams && $scope !== null) {
            throw new AuthorizationException('Roles cannot be scoped when permission teams are disabled.');
        }

        if ($this->registrar->teams && $scope !== null && config('authz.scopes.enabled', false) && (! is_string($scope) || ! Str::isUuid($scope))) {
            throw new AuthorizationException('Invalid role scope identifier.');
        }

        $connection = (new Role)->getConnection();

        $role = $connection->transaction(function () use ($id, $name, $guard, $scope, $permissionNames, $connection): Role {
            if ($this->registrar->teams) {
                ManagedScopeLock::acquire($connection, [$scope]);
            }

            $role = $id === null ? new Role : Role::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $attributes = ['name' => $name, 'guard_name' => $guard];
            $teamsKey = $this->registrar->teamsKey;
            if ($this->registrar->teams) {
                $attributes[$teamsKey] = $scope;
            }

            $duplicate = Role::query()->where($attributes);
            if ($role->exists) {
                $duplicate->where($role->getKeyName(), '!=', $role->getKey());
            }

            if ($duplicate->exists()) {
                throw RoleAlreadyExists::create($name, $guard);
            }

            if ($role->exists && (
                $guard !== $role->getAttribute('guard_name')
                || ($this->registrar->teams && (string) $scope !== (string) $role->getAttribute($teamsKey))
            )) {
                $assigned = $connection->table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
                    ->where($this->registrar->pivotRole, $role->getKey())
                    ->exists();

                if ($assigned) {
                    throw new AuthorizationException('An assigned role cannot change its guard or scope.');
                }
            }

            $role->fill($attributes);

            if ($role->exists) {
                if ($role->fireLifecycleEvent('saving') === false || $role->fireLifecycleEvent('updating') === false) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                if ($role->usesTimestamps() && ! $role->isDirty('updated_at')) {
                    $role->setAttribute('updated_at', CarbonImmutable::now());
                }

                $dirty = $role->getDirty();

                if ($dirty !== [] && $connection->table('roles')->where($role->getKeyName(), $role->getKey())->update($dirty) < 1) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                $role->syncOriginal();
                $role->fireLifecycleEvent('updated', false);
                $role->fireLifecycleEvent('saved', false);
            } else {
                if ($role->fireLifecycleEvent('saving') === false) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                if ($role->usesUniqueIds()) {
                    $role->setUniqueIds();
                }

                if ($role->fireLifecycleEvent('creating') === false) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                if ($role->usesTimestamps()) {
                    $now = CarbonImmutable::now();

                    if (! $role->isDirty('created_at')) {
                        $role->setAttribute('created_at', $now);
                    }

                    if (! $role->isDirty('updated_at')) {
                        $role->setAttribute('updated_at', $now);
                    }
                }

                if ($connection->table('roles')->insert($role->getAttributes()) !== true) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                $role->exists = true;
                $role->syncOriginal();
                $role->fireLifecycleEvent('created', false);
                $role->fireLifecycleEvent('saved', false);
            }

            $this->permissions->execute($role, $permissionNames);

            return $role;
        });

        $this->registrar->forgetCachedPermissions();

        return $role;
    }
}
