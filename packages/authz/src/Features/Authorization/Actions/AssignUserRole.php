<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;

final readonly class AssignUserRole
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function execute(Model $user, string $roleId): void
    {
        if (! method_exists($user, 'assignRole')) {
            throw new InvalidArgumentException('The user model must support role assignment.');
        }

        if (! Str::isUuid($roleId)) {
            throw new AuthorizationException('Invalid authorization identifier.');
        }

        $registrar = $this->registrar;
        $connection = (new Role)->getConnection();

        if ($user->getConnection() !== $connection) {
            throw new AuthorizationException('Authorization mutations require a shared database connection.');
        }

        $connection->transaction(function () use ($user, $roleId, $registrar, $connection): void {
            if ($registrar->teams) {
                ManagedScopeLock::acquire($connection, [$registrar->getPermissionsTeamId()]);
            }

            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $role = Role::query()->whereKey($roleId)->lockForUpdate()->firstOrFail();

            if ($registrar->teams) {
                $scope = $role->getAttribute($registrar->teamsKey);

                if ($scope !== null && (string) $scope !== (string) $registrar->getPermissionsTeamId()) {
                    throw new AuthorizationException('The selected role does not belong to the current team.');
                }
            }

            $user->assignRole($role);
        });
    }
}
