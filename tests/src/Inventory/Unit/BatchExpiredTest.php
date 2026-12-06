<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Traceability\Events\BatchExpired;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;

it('exposes the expired batch identity and remaining quantity', function (): void {
    $item = new InventoryItem;
    $batch = (new InventoryBatch)->forceFill([
        'batch_number' => 'BATCH-002',
        'quantity_on_hand' => 50,
    ]);

    $event = new BatchExpired($batch, $item);

    expect($event->batch)->toBe($batch)
        ->and($event->inventoryable)->toBe($item)
        ->and($event->getBatchNumber())->toBe('BATCH-002')
        ->and($event->getRemainingQuantity())->toBe(50);
});
