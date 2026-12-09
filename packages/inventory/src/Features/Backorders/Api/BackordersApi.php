<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Backorders\Api;

interface BackordersApi
{
    public function inventoryBackorderModelClass(): string;

    /** @return list<string> */
    public function openStatuses(): array;
}
