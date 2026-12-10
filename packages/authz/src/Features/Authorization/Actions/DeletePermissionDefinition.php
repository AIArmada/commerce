<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

final readonly class DeletePermissionDefinition
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function execute(string $id): bool
    {
        $connection = (new Permission)->getConnection();

        $connection->transaction(function () use ($id, $connection): void {
            $record = Permission::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($record->fireLifecycleEvent('deleting') === false) {
                throw new RuntimeException('Authorization definition deletion was rejected.');
            }

            if ($connection->table('permissions')->where($record->getKeyName(), $id)->delete() < 1) {
                throw new RuntimeException('Authorization definition deletion was rejected.');
            }

            $pivot = $this->registrar->pivotPermission;
            $connection->table('model_has_permissions')->where($pivot, $id)->delete();
            $connection->table('role_has_permissions')->where($pivot, $id)->delete();

            $record->exists = false;
            $record->fireLifecycleEvent('deleted', false);
        });

        $this->registrar->forgetCachedPermissions();

        return true;
    }
}
