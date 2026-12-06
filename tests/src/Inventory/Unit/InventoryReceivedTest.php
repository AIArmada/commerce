<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Stock\Events\InventoryReceived;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;

it('exposes the receipt event payload without requiring persistence', function (): void {
    $item = new InventoryItem;
    $level = new InventoryLevel;
    $movement = new InventoryMovement;

    $event = new InventoryReceived($item, $level, $movement);

    expect($event->inventoryable)->toBe($item)
        ->and($event->level)->toBe($level)
        ->and($event->movement)->toBe($movement);
});
