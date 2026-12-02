<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final readonly class SyncRolePermissions
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /** @param list<string> $permissionNames */
    public function execute(Role $role, array $permissionNames): void
    {
        $role->getConnection()->transaction(function () use ($role, $permissionNames): void {
            $role = $role->newQuery()->whereKey($role->getKey())->lockForUpdate()->firstOrFail();

            /** @var class-string<Permission> $permissionClass */
            $permissionClass = $this->registrar->getPermissionClass();
            $permissions = $permissionClass::query()
                ->where('guard_name', $role->guard_name)
                ->whereIn('name', $permissionNames)
                ->orderBy((new $permissionClass)->getKeyName())
                ->lockForUpdate()
                ->get();

            $missing = array_values(array_diff($permissionNames, $permissions->pluck('name')->all()));

            if ($missing !== []) {
                throw PermissionDoesNotExist::create($missing[0], $role->guard_name);
            }

            $role->syncPermissions($permissions);
        });

        $this->registrar->forgetCachedPermissions();
    }
}
