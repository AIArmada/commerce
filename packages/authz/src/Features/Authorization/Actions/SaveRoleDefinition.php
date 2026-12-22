<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use AIArmada\Authz\Support\UserWildcardPermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Spatie\Permission\Exceptions\RoleAlreadyExists;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final readonly class SaveRoleDefinition
{
    public function __construct(
        private PermissionRegistrar $registrar,
        private SyncRolePermissions $permissions,
        private EnsurePermissions $ensurePermissions,
    ) {}

    /**
     * @param  list<string>  $permissionNames
     * @param  list<string>  $ensurePermissionNames
     */
    public function execute(?string $id, string $name, string $guard, string | int | null $scope, array $permissionNames, array $ensurePermissionNames = []): Role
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

        $permissionNames = array_values(array_unique($permissionNames));
        $toEnsure = array_values(array_intersect($permissionNames, array_values(array_unique($ensurePermissionNames))));

        foreach ($toEnsure as $permissionName) {
            if ($permissionName === '' || mb_strlen($permissionName) > 255 || mb_trim($permissionName) !== $permissionName) {
                throw new InvalidArgumentException('A valid permission name is required.');
            }
        }

        /** @var class-string<Role> $roleClass */
        $roleClass = $this->registrar->getRoleClass();
        $model = new $roleClass;
        $connection = $model->getConnection();

        if ($toEnsure !== []) {
            $permissionClass = $this->registrar->getPermissionClass();
            $permissionModel = new $permissionClass;

            if (! $permissionModel instanceof Model) {
                throw new LogicException('The configured permission must be an Eloquent model.');
            }

            if ($permissionModel->getConnection() !== $connection) {
                throw new AuthorizationException('Authorization mutations require a shared database connection.');
            }
        }

        $role = $connection->transaction(function () use ($id, $name, $guard, $scope, $permissionNames, $toEnsure, $model, $connection): Role {
            if ($this->registrar->teams) {
                ManagedScopeLock::acquire($connection, [$scope]);
            }

            $role = $id === null ? $model : $model->newQuery()->whereKey($id)->lockForUpdate()->firstOrFail();
            $attributes = ['name' => $name, 'guard_name' => $guard];
            $teamsKey = $this->registrar->teamsKey;
            if ($this->registrar->teams) {
                $attributes[$teamsKey] = $scope;
            }

            $duplicate = $model->newQuery()->where($attributes);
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
            if (! $role->saveOrFail()) {
                throw new RuntimeException('Authorization definition save was rejected.');
            }

            if ($toEnsure !== []) {
                $this->ensurePermissions->execute($guard, $toEnsure);
            }

            $this->permissions->execute($role, $permissionNames);

            return $role;
        });

        $this->registrar->forgetCachedPermissions();
        UserWildcardPermissions::flushCache();

        return $role;
    }
}
