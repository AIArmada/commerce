<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Api;

final readonly class InventoryShipmentData
{
    public function __construct(
        public ?string $fromLocationId,
        public int $quantity,
    ) {}
}
