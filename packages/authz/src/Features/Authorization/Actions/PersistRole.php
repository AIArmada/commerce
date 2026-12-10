<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\ManagedScopeLock;
use Carbon\CarbonImmutable;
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

        $record = $connection->transaction(function () use ($attributes, $connection, $registrar): Role {
            if ($registrar->teams) {
                ManagedScopeLock::acquire($connection, [$attributes[$registrar->teamsKey] ?? null]);
            }

            $record = new Role;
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

            if ($connection->table('roles')->insert($record->getAttributes()) !== true) {
                throw new RuntimeException('Authorization definition creation was rejected.');
            }

            $record->exists = true;
            $record->syncOriginal();
            $record->fireLifecycleEvent('created', false);
            $record->fireLifecycleEvent('saved', false);

            return $record;
        });

        $registrar->forgetCachedPermissions();

        return $record;
    }
}
