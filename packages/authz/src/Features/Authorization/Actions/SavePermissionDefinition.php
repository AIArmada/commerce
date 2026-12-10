<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\Exceptions\PermissionAlreadyExists;
use Spatie\Permission\PermissionRegistrar;

final readonly class SavePermissionDefinition
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function execute(?string $id, string $name, string $guard): Permission
    {
        $name = mb_trim($name);

        if ($name === '' || mb_strlen($name) > 255 || ! in_array($guard, (array) config('authz.guards', ['web']), true)) {
            throw new InvalidArgumentException('A valid permission name and configured guard are required.');
        }

        $connection = (new Permission)->getConnection();

        $permission = $connection->transaction(function () use ($id, $name, $guard, $connection): Permission {
            $permission = $id === null ? new Permission : Permission::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $attributes = ['name' => $name, 'guard_name' => $guard];
            $duplicate = Permission::query()->where($attributes);

            if ($permission->exists) {
                $duplicate->where($permission->getKeyName(), '!=', $permission->getKey());
            }

            if ($duplicate->exists()) {
                throw PermissionAlreadyExists::create($name, $guard);
            }

            if ($permission->exists && $guard !== $permission->getAttribute('guard_name')) {
                $pivot = $this->registrar->pivotPermission;
                $key = $permission->getKey();
                if ($connection->table((string) config('permission.table_names.role_has_permissions', 'role_has_permissions'))->where($pivot, $key)->exists()
                    || $connection->table((string) config('permission.table_names.model_has_permissions', 'model_has_permissions'))->where($pivot, $key)->exists()) {
                    throw new AuthorizationException('An assigned permission cannot change its guard.');
                }
            }

            $permission->fill($attributes);

            if ($permission->exists) {
                if ($permission->fireLifecycleEvent('saving') === false || $permission->fireLifecycleEvent('updating') === false) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                if ($permission->usesTimestamps() && ! $permission->isDirty('updated_at')) {
                    $permission->setAttribute('updated_at', CarbonImmutable::now());
                }

                $dirty = $permission->getDirty();

                if ($dirty !== [] && $connection->table('permissions')->where($permission->getKeyName(), $permission->getKey())->update($dirty) < 1) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                $permission->syncOriginal();
                $permission->fireLifecycleEvent('updated', false);
                $permission->fireLifecycleEvent('saved', false);
            } else {
                if ($permission->fireLifecycleEvent('saving') === false) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                if ($permission->usesUniqueIds()) {
                    $permission->setUniqueIds();
                }

                if ($permission->fireLifecycleEvent('creating') === false) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                if ($permission->usesTimestamps()) {
                    $now = CarbonImmutable::now();

                    if (! $permission->isDirty('created_at')) {
                        $permission->setAttribute('created_at', $now);
                    }

                    if (! $permission->isDirty('updated_at')) {
                        $permission->setAttribute('updated_at', $now);
                    }
                }

                if ($connection->table('permissions')->insert($permission->getAttributes()) !== true) {
                    throw new RuntimeException('Authorization definition save was rejected.');
                }

                $permission->exists = true;
                $permission->syncOriginal();
                $permission->fireLifecycleEvent('created', false);
                $permission->fireLifecycleEvent('saved', false);
            }

            return $permission;
        });

        $this->registrar->forgetCachedPermissions();

        return $permission;
    }
}
