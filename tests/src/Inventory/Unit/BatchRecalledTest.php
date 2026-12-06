<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Traceability\Events\BatchRecalled;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use Illuminate\Database\Eloquent\Collection;

it('exposes recalled batches and totals the affected quantities', function (): void {
    $item = new InventoryItem;
    $batches = new Collection([
        (new InventoryBatch)->forceFill(['batch_number' => 'BATCH-003', 'quantity_on_hand' => 25]),
        (new InventoryBatch)->forceFill(['batch_number' => 'BATCH-004', 'quantity_on_hand' => 15]),
    ]);

    $event = new BatchRecalled($batches, 'Safety recall', $item);

    expect($event->batches)->toBe($batches)
        ->and($event->reason)->toBe('Safety recall')
        ->and($event->inventoryable)->toBe($item)
        ->and($event->getTotalQuantityAffected())->toBe(40)
        ->and($event->getBatchNumbers())->toBe(['BATCH-003', 'BATCH-004']);
});
