<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

final readonly class PersistPermission
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /** @param array<string, mixed> $attributes */
    public function execute(array $attributes): Permission
    {
        $record = new Permission;
        $connection = $record->getConnection();
        $keyName = $record->getKeyName();
        $id = $attributes[$keyName] ?? (string) Str::uuid();
        $now = CarbonImmutable::now();

        $attributes[$keyName] = $id;
        $attributes['created_at'] ??= $now;
        $attributes['updated_at'] ??= $now;

        if ($connection->table('permissions')->insert($attributes) !== true) {
            throw new RuntimeException('Authorization definition creation was rejected.');
        }

        $persisted = Permission::query()->whereKey($id)->first();

        if ($persisted === null) {
            throw new RuntimeException('Authorization definition creation was rejected.');
        }

        $this->registrar->forgetCachedPermissions();

        return $persisted;
    }
}
