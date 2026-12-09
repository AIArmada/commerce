<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Data;

final readonly class InventoryBatchData
{
    public function __construct(
        public string $id,
        public string $batchNumber,
        public string $status,
    ) {}
}
