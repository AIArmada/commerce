<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use Carbon\CarbonImmutable;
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

        $record->fill($attributes);

        if ($record->fireLifecycleEvent('saving') === false) {
            throw new RuntimeException('Authorization definition creation was rejected.');
        }

        if ($record->usesUniqueIds()) {
            $record->setUniqueIds();
        }

        if ($record->fireLifecycleEvent('creating') === false) {
            throw new RuntimeException('Authorization definition creation was rejected.');
        }

        if ($record->usesTimestamps()) {
            $now = CarbonImmutable::now();

            if (! $record->isDirty('created_at')) {
                $record->setAttribute('created_at', $now);
            }

            if (! $record->isDirty('updated_at')) {
                $record->setAttribute('updated_at', $now);
            }
        }

        if ($connection->table('permissions')->insert($record->getAttributes()) !== true) {
            throw new RuntimeException('Authorization definition creation was rejected.');
        }

        $record->exists = true;
        $record->syncOriginal();
        $record->fireLifecycleEvent('created', false);
        $record->fireLifecycleEvent('saved', false);

        $this->registrar->forgetCachedPermissions();

        return $record;
    }
}
