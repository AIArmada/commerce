<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Inventory\Data\ScopedCapacityLine;

interface ScopedCapacityCheckoutProviderInterface
{
    /** @return list<ScopedCapacityLine> */
    public function linesFor(CheckoutSession $session): array;
}
