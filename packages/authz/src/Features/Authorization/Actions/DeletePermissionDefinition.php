<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

final readonly class DeletePermissionDefinition
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function execute(string $id): bool
    {
        /** @var class-string<Permission> $modelClass */
        $modelClass = $this->registrar->getPermissionClass();
        $model = new $modelClass;
        $connection = $model->getConnection();

        $connection->transaction(function () use ($id, $model, $connection): void {
            $record = $model->newQuery()->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($connection->table('permissions')->where($record->getKeyName(), $id)->delete() < 1) {
                throw new RuntimeException('Authorization definition deletion was rejected.');
            }

            $pivot = $this->registrar->pivotPermission;
            $connection->table('model_has_permissions')->where($pivot, $id)->delete();
            $connection->table('role_has_permissions')->where($pivot, $id)->delete();
        });

        $this->registrar->forgetCachedPermissions();

        return true;
    }
}
