<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Persistence;

use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use Closure;
use LogicException;
use WeakMap;

final class InventoryLevelWriteGuard
{
    /** @var WeakMap<InventoryLevel, string>|null */
    private static ?WeakMap $active = null;

    public static function allows(InventoryLevel $level, string $operation): bool
    {
        return self::$active !== null && (self::$active[$level] ?? null) === $operation;
    }

    /** @param Closure(): bool $write */
    public static function run(InventoryLevel $level, string $operation, Closure $write): bool
    {
        if ($level->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Inventory balance mutations require an owning transaction.');
        }

        $active = self::$active ??= new WeakMap;

        if (isset($active[$level])) {
            throw new LogicException('Inventory level is already being mutated.');
        }

        $active[$level] = $operation;

        try {
            return $write();
        } finally {
            unset($active[$level]);
        }
    }
}
