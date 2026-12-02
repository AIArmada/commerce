<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\PermissionRegistrar;

final readonly class EnsureRoleDefinition
{
    public function __construct(private PermissionRegistrar $registrar, private EnsurePermissions $ensurePermissions) {}

    /** @param list<string> $permissions */
    public function execute(string $name, string $guard, string | int | null $scope, array $permissions, bool $prune): Role
    {
        $uniquePermissions = array_values(array_unique($permissions));

        if ($name === '' || $guard === '') {
            throw new InvalidArgumentException('Role name and guard are required.');
        }

        $connection = (new Role)->getConnection();

        return $connection->transaction(function () use ($name, $guard, $scope, $uniquePermissions, $prune, $connection): Role {
            if ($this->registrar->teams) {
                ManagedScopeLock::acquire($connection, [$scope]);
            }

            $attributes = ['name' => $name, 'guard_name' => $guard];

            if ($this->registrar->teams) {
                $attributes[$this->registrar->teamsKey] = $scope;
            }

            $role = Role::query()->firstOrCreate($attributes);

            if (! $role->exists) {
                throw new RuntimeException('Authorization definition creation was rejected.');
            }

            $role = Role::query()->where($attributes)->whereKey($role->getKey())->lockForUpdate()->firstOrFail();

            $this->ensurePermissions->execute($guard, $uniquePermissions);

            $models = Permission::query()
                ->where('guard_name', $guard)
                ->whereIn('name', $uniquePermissions)
                ->orderBy((new Permission)->getKeyName())
                ->lockForUpdate()
                ->get();

            $missing = array_values(array_diff($uniquePermissions, $models->pluck('name')->all()));

            if ($missing !== []) {
                throw PermissionDoesNotExist::create($missing[0], $guard);
            }

            if ($prune) {
                $role->syncPermissions($models);
            } elseif ($models->isNotEmpty()) {
                $role->givePermissionTo($models);
            }

            return $role;
        });
    }
}
