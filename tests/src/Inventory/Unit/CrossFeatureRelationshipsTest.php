<?php

declare(strict_types=1);

use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryDemandHistory;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerialHistory;
use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

it('composes cross-feature relationships with their original keys and related models', function (string $source, string $name, string $target, string $foreignKey, string $type): void {
    $model = new $source;
    $relation = $model->{$name}();

    expect($relation)->toBeInstanceOf($type)
        ->and($relation->getRelated())->toBeInstanceOf($target)
        ->and($relation->getForeignKeyName())->toBe($foreignKey);

    if ($relation instanceof BelongsTo) {
        expect($relation->getRelationName())->toBe($name);
    }
})->with([
    'InventoryBackorder.location' => [InventoryBackorder::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
    'InventoryDemandHistory.location' => [InventoryDemandHistory::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
    'InventoryReorderSuggestion.location' => [InventoryReorderSuggestion::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
    'InventoryAllocation.level' => [InventoryAllocation::class, 'level', InventoryLevel::class, 'level_id', BelongsTo::class],
    'InventoryAllocation.location' => [InventoryAllocation::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
    'InventoryAllocation.batch' => [InventoryAllocation::class, 'batch', InventoryBatch::class, 'batch_id', BelongsTo::class],
    'InventoryLevel.allocations' => [InventoryLevel::class, 'allocations', InventoryAllocation::class, 'level_id', HasMany::class],
    'InventoryLocation.allocations' => [InventoryLocation::class, 'allocations', InventoryAllocation::class, 'location_id', HasMany::class],
    'InventoryMovement.batch' => [InventoryMovement::class, 'batch', InventoryBatch::class, 'batch_id', BelongsTo::class],
    'InventoryBatch.allocations' => [InventoryBatch::class, 'allocations', InventoryAllocation::class, 'batch_id', HasMany::class],
    'InventoryBatch.location' => [InventoryBatch::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
    'InventoryBatch.movements' => [InventoryBatch::class, 'movements', InventoryMovement::class, 'batch_id', HasMany::class],
    'InventorySerial.location' => [InventorySerial::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
    'InventorySerialHistory.fromLocation' => [InventorySerialHistory::class, 'fromLocation', InventoryLocation::class, 'from_location_id', BelongsTo::class],
    'InventorySerialHistory.toLocation' => [InventorySerialHistory::class, 'toLocation', InventoryLocation::class, 'to_location_id', BelongsTo::class],
    'InventoryCostLayer.location' => [InventoryCostLayer::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
    'InventoryCostLayer.batch' => [InventoryCostLayer::class, 'batch', InventoryBatch::class, 'batch_id', BelongsTo::class],
    'InventoryValuationSnapshot.location' => [InventoryValuationSnapshot::class, 'location', InventoryLocation::class, 'location_id', BelongsTo::class],
]);
