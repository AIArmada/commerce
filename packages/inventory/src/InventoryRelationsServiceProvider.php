<?php

declare(strict_types=1);

namespace AIArmada\Inventory;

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
use Illuminate\Support\ServiceProvider;

/**
 * Composes cross-feature Eloquent relationships without coupling feature implementations.
 */
final class InventoryRelationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        InventoryBackorder::resolveRelationUsing('location', static fn (InventoryBackorder $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
        InventoryDemandHistory::resolveRelationUsing('location', static fn (InventoryDemandHistory $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
        InventoryReorderSuggestion::resolveRelationUsing('location', static fn (InventoryReorderSuggestion $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
        InventoryAllocation::resolveRelationUsing('level', static fn (InventoryAllocation $model): BelongsTo => $model->belongsTo(InventoryLevel::class, 'level_id', null, 'level'));
        InventoryAllocation::resolveRelationUsing('location', static fn (InventoryAllocation $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
        InventoryAllocation::resolveRelationUsing('batch', static fn (InventoryAllocation $model): BelongsTo => $model->belongsTo(InventoryBatch::class, 'batch_id', null, 'batch'));
        InventoryLevel::resolveRelationUsing('allocations', static fn (InventoryLevel $model): HasMany => $model->hasMany(InventoryAllocation::class, 'level_id'));
        InventoryLocation::resolveRelationUsing('allocations', static fn (InventoryLocation $model): HasMany => $model->hasMany(InventoryAllocation::class, 'location_id'));
        InventoryMovement::resolveRelationUsing('batch', static fn (InventoryMovement $model): BelongsTo => $model->belongsTo(InventoryBatch::class, 'batch_id', null, 'batch'));
        InventoryBatch::resolveRelationUsing('allocations', static fn (InventoryBatch $model): HasMany => $model->hasMany(InventoryAllocation::class, 'batch_id'));
        InventoryBatch::resolveRelationUsing('location', static fn (InventoryBatch $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
        InventoryBatch::resolveRelationUsing('movements', static fn (InventoryBatch $model): HasMany => $model->hasMany(InventoryMovement::class, 'batch_id'));
        InventorySerial::resolveRelationUsing('location', static fn (InventorySerial $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
        InventorySerialHistory::resolveRelationUsing('fromLocation', static fn (InventorySerialHistory $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'from_location_id', null, 'fromLocation'));
        InventorySerialHistory::resolveRelationUsing('toLocation', static fn (InventorySerialHistory $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'to_location_id', null, 'toLocation'));
        InventoryCostLayer::resolveRelationUsing('location', static fn (InventoryCostLayer $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
        InventoryCostLayer::resolveRelationUsing('batch', static fn (InventoryCostLayer $model): BelongsTo => $model->belongsTo(InventoryBatch::class, 'batch_id', null, 'batch'));
        InventoryValuationSnapshot::resolveRelationUsing('location', static fn (InventoryValuationSnapshot $model): BelongsTo => $model->belongsTo(InventoryLocation::class, 'location_id', null, 'location'));
    }
}
