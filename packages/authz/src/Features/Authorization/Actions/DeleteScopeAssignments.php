<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Authz\Features\Authorization\Models\Role;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\Permission\PermissionRegistrar;

final readonly class DeleteScopeAssignments
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function execute(AuthzScope $scope): void
    {
        if (! $this->registrar->teams) {
            return;
        }

        $teamsKey = (string) $this->registrar->teamsKey;
        /** @var class-string<Model> $roleClass */
        $roleClass = config('permission.models.role', Role::class);
        $role = new $roleClass;
        $roleKey = $role->getKeyName();
        $rolePivotKey = $this->registrar->pivotRole;
        $connection = $role->getConnection();

        if ($scope->getConnection() !== $connection) {
            throw new LogicException('Authorization scope cleanup requires a shared database connection.');
        }

        $connection->transaction(function () use ($connection, $scope, $teamsKey, $roleKey, $rolePivotKey): void {
            $roleIds = $connection->table('roles')
                ->where($teamsKey, $scope->getKey())
                ->orderBy($roleKey)
                ->lockForUpdate()
                ->pluck($roleKey)
                ->all();

            $connection->table('model_has_roles')
                ->where($teamsKey, $scope->getKey())
                ->delete();
            $connection->table('model_has_permissions')
                ->where($teamsKey, $scope->getKey())
                ->delete();

            if ($roleIds !== []) {
                $connection->table('model_has_roles')
                    ->whereIn($rolePivotKey, $roleIds)
                    ->delete();
                $connection->table('role_has_permissions')
                    ->whereIn($rolePivotKey, $roleIds)
                    ->delete();
            }

            $connection->table('roles')
                ->where($teamsKey, $scope->getKey())
                ->delete();
        });

        $this->registrar->forgetCachedPermissions();
    }
}
