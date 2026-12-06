<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Stock\Events\OutOfInventory;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;

it('exposes the stockout event payload and location identity', function (): void {
    $item = new InventoryItem;
    $locationId = '00000000-0000-0000-0000-000000000001';
    $level = (new InventoryLevel)->forceFill(['location_id' => $locationId]);

    $event = new OutOfInventory($item, $level);

    expect($event->inventoryable)->toBe($item)
        ->and($event->level)->toBe($level)
        ->and($event->getLocationId())->toBe($locationId);
});
