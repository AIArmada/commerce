<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Api;

interface InventoryValues
{
    public function total(string $method, string $currency): int;

    /** @return list<array{inventoryable_type: string, inventoryable_id: string, total_value: int, overall_value: int}> */
    public function rankedItems(string $method, string $currency, int $limit): array;

    /**
     * @param  list<array{inventoryable_type: string, inventoryable_id: string, location_id: string}>  $items
     * @return array<string, array<string, array<string, int>>>
     */
    public function byItemsAtLocations(string $method, string $currency, array $items): array;

    /** @return array<string, int> */
    public function byLocation(string $method, string $currency): array;
}
