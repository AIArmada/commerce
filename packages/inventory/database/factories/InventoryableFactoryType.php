<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Database\Factories;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;

final readonly class InventoryableFactoryType
{
    public static function resolve(): string
    {
        $type = config('inventory.models.product') ?? 'AIArmada\\Products\\Models\\Product';

        if (! is_string($type) || ! is_a($type, Model::class, true)) {
            throw new LogicException('Configure inventory.models.product or supply the inventoryable type explicitly.');
        }

        return (string) Relation::getMorphAlias($type);
    }
}
