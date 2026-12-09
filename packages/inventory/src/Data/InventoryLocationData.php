<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Data;

final readonly class InventoryLocationData
{
    public function __construct(
        public string $id,
        public string $name,
        public string $code,
    ) {}
}
