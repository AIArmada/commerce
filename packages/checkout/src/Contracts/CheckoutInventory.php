<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Contracts;

use AIArmada\Inventory\Data\ReservationLine;
use AIArmada\Inventory\Data\ReservationOutcome;

interface CheckoutInventory extends InventoryCompensationInterface
{
    /** @param list<ReservationLine> $lines */
    public function reserve(string $reference, array $lines, int $ttl = 900): ReservationOutcome;
}
