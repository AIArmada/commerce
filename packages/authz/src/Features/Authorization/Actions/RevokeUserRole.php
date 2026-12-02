<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Spatie\Permission\Exceptions\RoleDoesNotExist;

final readonly class RevokeUserRole
{
    public function execute(Model $user, string $roleName): void
    {
        if (! method_exists($user, 'removeRole')) {
            throw new InvalidArgumentException('The user model must support role removal.');
        }

        $connection = (new Role)->getConnection();

        if ($user->getConnection() !== $connection) {
            throw new AuthorizationException('Authorization mutations require a shared database connection.');
        }

        $connection->transaction(function () use ($user, $roleName): void {
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            try {
                $user->removeRole($roleName);
            } catch (RoleDoesNotExist) {
            }
        });
    }
}
