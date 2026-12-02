<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\Role;
use RuntimeException;

final readonly class PersistRole
{
    /** @param array<string, mixed> $attributes */
    public function execute(array $attributes): Role
    {
        $record = Role::query()->create($attributes);

        if (! $record->exists) {
            throw new RuntimeException('Authorization definition creation was rejected.');
        }

        return $record;
    }
}
