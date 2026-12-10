<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Inventory\Database\Factories\InventoryCostLayerFactory;
use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Features\Stock\Api\LocationVisibility;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Inventory\Features\Traceability\Api\BatchIdentity;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use AIArmada\Inventory\Features\Valuation\Actions\RestoreInventoryCostLayerFromAudit;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use AIArmada\Inventory\Support\InventoryOwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Models\Audit;

/**
 * @property string $id
 * @property string $inventoryable_type
 * @property string $inventoryable_id
 * @property string|null $location_id
 * @property string|null $batch_id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property int $quantity
 * @property int $remaining_quantity
 * @property int $unit_cost_minor
 * @property int $total_cost_minor
 * @property string $currency
 * @property string|null $reference
 * @property CostingMethod $costing_method
 * @property CarbonImmutable $layer_date
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read int $units
 * @property-read int $value
 * @property-read Model $inventoryable
 * @property-read Model|null $location
 * @property-read Model|null $batch
 */
final class InventoryCostLayer extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected $table = 'inventory_cost_layers';

    protected static string $ownerScopeConfigKey = 'inventory.owner';

    protected $fillable = [
        'inventoryable_type',
        'inventoryable_id',
        'location_id',
        'batch_id',
        'quantity',
        'remaining_quantity',
        'unit_cost_minor',
        'total_cost_minor',
        'currency',
        'reference',
        'costing_method',
        'layer_date',
    ];

    protected static function booted(): void
    {
        static::saving(function (InventoryCostLayer $layer): void {
            if (! InventoryOwnerScope::isEnabled()) {
                return;
            }

            InventoryOwnerWriteGuard::assertSaving($layer, null, 'Inventory cost layer');

            $owner = InventoryOwnerScope::resolveOwner();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            if ($layer->exists && ! InventoryOwnerScope::forMutation(self::query())->whereKey($layer->getKey())->exists()) {
                throw new AuthorizationException('Cost layer is not writable in the current owner context.');
            }

            $resolvedOwnerType = null;
            $resolvedOwnerId = null;
            $ownerResolvedFromRelation = false;

            if ($layer->location_id !== null) {
                $location = app(LocationVisibility::class)->writableOwner($layer->location_id);

                if ($location === null) {
                    throw new AuthorizationException('Invalid location for current owner context.');
                }

                $resolvedOwnerType = $location['owner_type'];
                $resolvedOwnerId = $location['owner_id'];
                $ownerResolvedFromRelation = true;
            }

            if ($layer->batch_id !== null) {
                $batch = app(BatchIdentity::class)->writableIdentity($layer->batch_id);

                if ($batch === null) {
                    throw new AuthorizationException('Invalid batch for current owner context.');
                }

                if ($batch['inventoryable_type'] !== $layer->inventoryable_type
                    || (string) $batch['inventoryable_id'] !== (string) $layer->inventoryable_id) {
                    throw new AuthorizationException('Batch inventory identity does not match cost layer.');
                }

                if ($layer->location_id !== null && $batch['location_id'] !== $layer->location_id) {
                    throw new AuthorizationException('Batch location does not match cost layer location.');
                }

                if ($ownerResolvedFromRelation
                    && ($resolvedOwnerType !== $batch['owner_type'] || (string) $resolvedOwnerId !== (string) $batch['owner_id'])) {
                    throw new AuthorizationException('Owner mismatch between cost layer location and batch.');
                }

                $resolvedOwnerType = $batch['owner_type'];
                $resolvedOwnerId = $batch['owner_id'];
                $ownerResolvedFromRelation = true;
            }

            if ($ownerResolvedFromRelation && $resolvedOwnerType === null && $resolvedOwnerId === null) {
                if ($layer->owner_type !== null || $layer->owner_id !== null) {
                    throw new AuthorizationException('Owner mismatch for inventory cost layer.');
                }

                $layer->removeOwner();

                return;
            }

            if (! $ownerResolvedFromRelation && $resolvedOwnerType === null && $resolvedOwnerId === null) {
                if ($layer->owner_type !== null || $layer->owner_id !== null) {
                    return;
                }

                if (! OwnerScopeConfigFactory::fromConfig('inventory.owner')->autoAssignOnCreate) {
                    InventoryOwnerWriteGuard::assertOwnerResolved($layer, 'Inventory cost layer');

                    return;
                }

                if ($owner === null) {
                    return;
                }

                $layer->assignOwner($owner);

                return;
            }

            if (($layer->owner_type !== null || $layer->owner_id !== null)
                && ($layer->owner_type !== $resolvedOwnerType || $layer->owner_id !== $resolvedOwnerId)) {
                throw new AuthorizationException('Owner mismatch for inventory cost layer.');
            }

            $layer->owner_type = $resolvedOwnerType;
            $layer->owner_id = $resolvedOwnerId;
        });
    }

    /** @param Audit $audit */
    public function restoreToAuditState($audit, bool $old = true): bool
    {
        return app(RestoreInventoryCostLayerFromAudit::class)->handle($this, $audit, $old);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function inventoryable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(app(StockApi::class)->inventoryLocationModelClass(), 'location_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(app(TraceabilityApi::class)->inventoryBatchModelClass(), 'batch_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithVisibleLocation(Builder $query, bool $exactOwner = false): Builder
    {
        if (! InventoryOwnerScope::isEnabled()) {
            return $query;
        }

        return $query->where(function (Builder $layers) use ($exactOwner): void {
            $layers->whereNull('location_id')
                ->orWhereHas('location', fn (Builder $location): Builder => $exactOwner
                    ? InventoryOwnerScope::forMutation($location)
                    : InventoryOwnerScope::applyToLocationQuery($location));
        });
    }

    public function scopeWithRemainingQuantity(Builder $query): Builder
    {
        return $query->where('remaining_quantity', '>', 0);
    }

    public function scopeForModel(Builder $query, Model $model): Builder
    {
        return $query->where('inventoryable_type', $model->getMorphClass())
            ->where('inventoryable_id', $model->getKey());
    }

    public function scopeFifoOrder(Builder $query): Builder
    {
        return $query->orderBy('layer_date', 'asc')->orderBy('created_at', 'asc')->orderBy('id', 'asc');
    }

    public function scopeLifoOrder(Builder $query): Builder
    {
        return $query->orderBy('layer_date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    public function scopeUsingMethod(Builder $query, CostingMethod $method): Builder
    {
        return $query->where('costing_method', $method->value);
    }

    public function hasRemainingQuantity(): bool
    {
        return $this->remaining_quantity > 0;
    }

    public function isFullyConsumed(): bool
    {
        return $this->remaining_quantity === 0;
    }

    public function consumedQuantity(): int
    {
        return $this->quantity - $this->remaining_quantity;
    }

    public function remainingValue(): int
    {
        return $this->remaining_quantity * $this->unit_cost_minor;
    }

    public function consumedValue(): int
    {
        return $this->consumedQuantity() * $this->unit_cost_minor;
    }

    protected static function newFactory(): InventoryCostLayerFactory
    {
        return InventoryCostLayerFactory::new();
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'remaining_quantity' => 'integer',
            'unit_cost_minor' => 'integer',
            'total_cost_minor' => 'integer',
            'costing_method' => CostingMethod::class,
            'layer_date' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
