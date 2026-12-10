<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Inventory\Database\Factories\InventoryReorderSuggestionFactory;
use AIArmada\Inventory\Enums\ReorderSuggestionStatus;
use AIArmada\Inventory\Enums\ReorderUrgency;
use AIArmada\Inventory\Features\Replenishment\Actions\RestoreInventoryReorderSuggestionFromAudit;
use AIArmada\Inventory\Features\Stock\Api\LocationVisibility;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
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
 * @property string|null $supplier_leadtime_id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property ReorderSuggestionStatus $status
 * @property int $current_stock
 * @property int $reorder_point
 * @property int $suggested_quantity
 * @property int|null $economic_order_quantity
 * @property int|null $average_daily_demand
 * @property int|null $lead_time_days
 * @property CarbonImmutable|null $expected_stockout_date
 * @property ReorderUrgency $urgency
 * @property string $trigger_reason
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $order_id
 * @property CarbonImmutable|null $ordered_at
 * @property array<string, mixed>|null $calculation_details
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Model $inventoryable
 * @property-read Model|null $location
 * @property-read InventorySupplierLeadtime|null $supplierLeadtime
 */
final class InventoryReorderSuggestion extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected $table = 'inventory_reorder_suggestions';

    protected static string $ownerScopeConfigKey = 'inventory.owner';

    protected $fillable = [
        'inventoryable_type',
        'inventoryable_id',
        'location_id',
        'supplier_leadtime_id',
        'status',
        'current_stock',
        'reorder_point',
        'suggested_quantity',
        'economic_order_quantity',
        'average_daily_demand',
        'lead_time_days',
        'expected_stockout_date',
        'urgency',
        'trigger_reason',
        'approved_by',
        'approved_at',
        'order_id',
        'ordered_at',
        'calculation_details',
        'metadata',
    ];

    /** @param Audit $audit */
    public function restoreToAuditState($audit, bool $old = true): bool
    {
        return app(RestoreInventoryReorderSuggestionFromAudit::class)->handle($this, $audit, $old);
    }

    public function getAuditInclude(): array
    {
        return [
            'inventoryable_type',
            'inventoryable_id',
            'location_id',
            'supplier_leadtime_id',
            'status',
            'current_stock',
            'reorder_point',
            'suggested_quantity',
            'economic_order_quantity',
            'average_daily_demand',
            'lead_time_days',
            'expected_stockout_date',
            'urgency',
            'trigger_reason',
            'approved_by',
            'approved_at',
            'order_id',
            'ordered_at',
            'calculation_details',
            'metadata',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (InventoryReorderSuggestion $suggestion): void {
            if (! InventoryOwnerScope::isEnabled()) {
                return;
            }

            InventoryOwnerWriteGuard::assertSaving($suggestion, null, 'Inventory reorder suggestion');

            $owner = InventoryOwnerScope::resolveOwner();

            if ($suggestion->owner_type === null xor $suggestion->owner_id === null) {
                throw new AuthorizationException('Owner fields must be both set or both null.');
            }

            if ($owner === null) {
                if ($suggestion->owner_type !== null || $suggestion->owner_id !== null) {
                    throw new AuthorizationException('Cannot write owned reorder suggestions without an owner context.');
                }
            }

            if ($suggestion->location_id !== null) {
                $location = app(LocationVisibility::class)->writableOwner($suggestion->location_id);

                if ($location === null) {
                    throw new AuthorizationException('Invalid location for reorder suggestion in current owner context.');
                }

                if ($location['owner_type'] === null || $location['owner_id'] === null) {
                    $suggestion->removeOwner();
                } else {
                    $suggestion->owner_type = $location['owner_type'];
                    $suggestion->owner_id = $location['owner_id'];
                }
            }

            if ($suggestion->supplier_leadtime_id !== null) {
                $supplierLeadtime = InventoryOwnerScope::forMutation(InventorySupplierLeadtime::query())
                    ->select(['id', 'owner_type', 'owner_id'])
                    ->find($suggestion->supplier_leadtime_id);

                if (! $supplierLeadtime instanceof InventorySupplierLeadtime) {
                    throw new AuthorizationException('Invalid supplier leadtime for reorder suggestion in current owner context.');
                }

                $suggestionOwnerType = $suggestion->owner_type ?? $owner?->getMorphClass();
                $suggestionOwnerId = $suggestion->owner_id ?? $owner?->getKey();

                if ($suggestionOwnerType !== $supplierLeadtime->owner_type
                    || (string) $suggestionOwnerId !== (string) $supplierLeadtime->owner_id) {
                    throw new AuthorizationException('Reorder suggestion supplier leadtime must belong to the same owner context.');
                }

                if ($suggestion->owner_type === null && $suggestion->owner_id === null
                    && ($supplierLeadtime->owner_type !== null || $supplierLeadtime->owner_id !== null)) {
                    if ($owner === null) {
                        throw new AuthorizationException('Cannot write owned reorder suggestions without an owner context.');
                    }

                    $suggestion->assignOwner($owner);
                }
            }

            if ($suggestion->owner_type !== null || $suggestion->owner_id !== null) {
                return;
            }

            if ($owner === null) {
                return;
            }

            if (! OwnerScopeConfigFactory::fromConfig('inventory.owner')->autoAssignOnCreate) {
                InventoryOwnerWriteGuard::assertOwnerResolved($suggestion, 'Inventory reorder suggestion');

                return;
            }

            $suggestion->assignOwner($owner);
        });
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
     * @return BelongsTo<InventorySupplierLeadtime, $this>
     */
    public function supplierLeadtime(): BelongsTo
    {
        return $this->belongsTo(InventorySupplierLeadtime::class, 'supplier_leadtime_id');
    }

    public function scopeForModel(Builder $query, Model $model): Builder
    {
        return $query->where('inventoryable_type', $model->getMorphClass())
            ->where('inventoryable_id', $model->getKey());
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', ReorderSuggestionStatus::Pending->value);
    }

    public function scopeActionable(Builder $query): Builder
    {
        return $query->whereIn('status', [
            ReorderSuggestionStatus::Pending->value,
            ReorderSuggestionStatus::Approved->value,
        ]);
    }

    public function scopeByUrgency(Builder $query): Builder
    {
        return $query->orderByRaw("CASE urgency WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 WHEN 'low' THEN 4 ELSE 5 END");
    }

    public function scopeCritical(Builder $query): Builder
    {
        return $query->where('urgency', ReorderUrgency::Critical->value);
    }

    public function isActionable(): bool
    {
        return $this->status->isActionable();
    }

    public function daysUntilStockout(): ?int
    {
        if ($this->expected_stockout_date === null) {
            return null;
        }

        return (int) CarbonImmutable::now()->diffInDays($this->expected_stockout_date, false);
    }

    protected function getActivityLogName(): string
    {
        return 'inventory';
    }

    protected function casts(): array
    {
        return [
            'status' => ReorderSuggestionStatus::class,
            'urgency' => ReorderUrgency::class,
            'current_stock' => 'integer',
            'reorder_point' => 'integer',
            'suggested_quantity' => 'integer',
            'economic_order_quantity' => 'integer',
            'average_daily_demand' => 'integer',
            'lead_time_days' => 'integer',
            'expected_stockout_date' => 'date',
            'approved_at' => 'immutable_datetime',
            'ordered_at' => 'immutable_datetime',
            'calculation_details' => 'array',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): InventoryReorderSuggestionFactory
    {
        return InventoryReorderSuggestionFactory::new();
    }
}
