<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

final readonly class PersistRole
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /** @param array<string, mixed> $attributes */
    public function execute(array $attributes): Role
    {
        $connection = (new Role)->getConnection();
        $registrar = $this->registrar;

        return $connection->transaction(function () use ($attributes, $connection, $registrar): Role {
            if ($registrar->teams) {
                ManagedScopeLock::acquire($connection, [$attributes[$registrar->teamsKey] ?? null]);
            }

            $record = Role::query()->create($attributes);

            if (! $record->exists) {
                throw new RuntimeException('Authorization definition creation was rejected.');
            }

            return $record;
        });
    }
}
