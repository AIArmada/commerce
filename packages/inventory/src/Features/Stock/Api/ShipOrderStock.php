<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Api;

interface ShipOrderStock
{
    public function shipOrderStock(string $type, string $id, string $locationId, int $quantity, string $orderId, string $orderNumber): void;
}
