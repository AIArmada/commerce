<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\FilamentInventory\Actions\CycleCountAction;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;

beforeEach(function (): void {
    config()->set('inventory.owner.enabled', false);
});

it('records a cycle count using server-side quantity and preserves exact movement values', function (int $initial, int $counted, array $submitted): void {
    $item = InventoryItem::create(['name' => 'Widget']);
    $location = InventoryLocation::factory()->create();

    app(InventoryService::class)->receive(model: $item, locationId: $location->id, quantity: $initial);

    (CycleCountAction::make()->getActionFunction())($item, [
        'location_id' => $location->id,
        'counted_quantity' => $counted,
        ...$submitted,
    ], app(StockApi::class));

    $level = InventoryLevel::query()
        ->where('inventoryable_type', $item->getMorphClass())
        ->where('inventoryable_id', $item->getKey())
        ->where('location_id', $location->id)
        ->firstOrFail();

    $movement = InventoryMovement::query()->where('reason', 'cycle_count')->sole();

    expect((int) $level->quantity_on_hand)->toBe($counted)
        ->and($movement->quantity)->toBe(abs($counted - $initial))
        ->and($movement->quantity_before)->toBe($initial)
        ->and($movement->quantity_after)->toBe($counted)
        ->and($movement->from_location_id)->toBe($counted < $initial ? $location->id : null)
        ->and($movement->to_location_id)->toBe($counted >= $initial ? $location->id : null);
})->with([
    'increase without submitted quantity' => [10, 12, []],
    'zero variance without submitted quantity' => [7, 7, []],
    'zero variance with submitted quantity' => [10, 10, ['system_quantity' => 10, 'counter' => 'Alice']],
    'decrease with forged quantity' => [10, 8, ['system_quantity' => 999, 'counter' => 'Bob']],
]);
