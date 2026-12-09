<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Api;

interface ValuationApi
{
    /** @return array{total_quantity: int, total_value: int, sku_count: int, location_count: int} */
    public function totalValuation(string $method): array;
}
