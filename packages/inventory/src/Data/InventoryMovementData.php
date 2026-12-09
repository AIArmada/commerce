<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Data;

final readonly class InventoryMovementData
{
    public function __construct(
        public string $id,
        public string $type,
        public int $quantityBefore,
        public int $quantityAfter,
    ) {}
}
