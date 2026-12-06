<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Traceability\Events\BatchCreated;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;

it('exposes the created batch identity and received quantity', function (): void {
    $item = new InventoryItem;
    $batch = (new InventoryBatch)->forceFill([
        'batch_number' => 'BATCH-001',
        'quantity_received' => 100,
    ]);

    $event = new BatchCreated($batch, $item);

    expect($event->batch)->toBe($batch)
        ->and($event->inventoryable)->toBe($item)
        ->and($event->getBatchNumber())->toBe('BATCH-001')
        ->and($event->getQuantityReceived())->toBe(100);
});
