<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\FilamentInventory\Support\TraceabilityLevelSelect;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;

beforeEach(function (): void {
    config()->set('inventory.owner.enabled', false);
});

it('searches traceability levels by inventoryable id using PostgreSQL UUID text casts', function (): void {
    $item = InventoryItem::create(['name' => 'Traceable Item']);
    $location = InventoryLocation::factory()->create(['name' => 'Trace Warehouse']);

    $level = InventoryLevel::factory()->create([
        'inventoryable_type' => $item->getMorphClass(),
        'inventoryable_id' => $item->getKey(),
        'location_id' => $location->id,
    ]);

    $results = TraceabilityLevelSelect::make()->getSearchResults(mb_substr((string) $item->getKey(), 0, 8));

    expect($results)->toHaveCount(1)
        ->and($results)->toHaveKey((string) $level->id)
        ->and(array_values($results)[0])->toContain('Trace Warehouse')
        ->and(TraceabilityLevelSelect::make()->getSearchResults('trace warehouse'))->toBe($results)
        ->and(TraceabilityLevelSelect::make()->getSearchResults('%_'))->toBe([]);
});
