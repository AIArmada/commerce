<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

final readonly class PersistRole
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /** @param array<string, mixed> $attributes */
    public function execute(array $attributes): Role
    {
        $model = new Role;
        $connection = $model->getConnection();
        $registrar = $this->registrar;
        $keyName = $model->getKeyName();
        $id = $attributes[$keyName] ?? (string) Str::uuid();
        $now = CarbonImmutable::now();

        $attributes[$keyName] = $id;
        $attributes['created_at'] ??= $now;
        $attributes['updated_at'] ??= $now;

        $record = $connection->transaction(function () use ($attributes, $connection, $registrar, $id): Role {
            if ($registrar->teams) {
                ManagedScopeLock::acquire($connection, [$attributes[$registrar->teamsKey] ?? null]);
            }

            if ($connection->table('roles')->insert($attributes) !== true) {
                throw new RuntimeException('Authorization definition creation was rejected.');
            }

            $persisted = Role::query()->whereKey($id)->first();

            if ($persisted === null) {
                throw new RuntimeException('Authorization definition creation was rejected.');
            }

            return $persisted;
        });

        $registrar->forgetCachedPermissions();

        return $record;
    }
}
