<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Api;

use AIArmada\Cart\Cart;

interface CartStockAllocation
{
    public function reserve(Cart $cart, int $ttlMinutes): void;
}
