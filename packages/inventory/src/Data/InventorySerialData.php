<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Data;

final readonly class InventorySerialData
{
    public function __construct(
        public string $id,
        public string $serialNumber,
        public string $status,
    ) {}
}
