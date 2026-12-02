<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use RuntimeException;

final readonly class PersistPermission
{
    /** @param array<string, mixed> $attributes */
    public function execute(array $attributes): Permission
    {
        $record = Permission::query()->create($attributes);

        if (! $record->exists) {
            throw new RuntimeException('Authorization definition creation was rejected.');
        }

        return $record;
    }
}
