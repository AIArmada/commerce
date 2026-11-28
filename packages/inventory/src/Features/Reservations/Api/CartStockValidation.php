<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Api;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Models\CartItem;

interface CartStockValidation
{
    /** @return array{available: bool, issues: array<string, array{name: string, requested: int, available: int, allocations: array<array{location_id: string, location_name: string, quantity: int}>}>} */
    public function validate(Cart $cart, ?CartItem $include = null): array;
}
