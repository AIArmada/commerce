<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Data;

final readonly class InventoryLevelData
{
    public function __construct(
        public string $id,
        public string $inventoryableType,
        public string $inventoryableId,
        public string $locationId,
        public int $quantityOnHand,
        public int $quantityReserved,
        public int $reorderPoint,
    ) {}
}
