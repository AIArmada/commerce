<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Backorders\Queries;

use AIArmada\Inventory\Features\Backorders\Api\BackordersApi;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;

final readonly class EloquentBackordersApi implements BackordersApi
{
    public function inventoryBackorderModelClass(): string
    {
        return InventoryBackorder::class;
    }

    public function openStatuses(): array
    {
        return InventoryBackorder::openStatuses();
    }
}
