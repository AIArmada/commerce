<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Inventory\Database\Factories\InventorySupplierLeadtimeFactory;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use AIArmada\Inventory\Support\InventoryOwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use InvalidArgumentException;
use OverflowException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $inventoryable_type
 * @property string $inventoryable_id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property string|null $supplier_id
 * @property int $lead_time_days
 * @property int $lead_time_variance_days
 * @property int $minimum_order_quantity
 * @property int $order_multiple
 * @property int|null $unit_cost_minor
 * @property string $currency
 * @property bool $is_primary
 * @property bool $is_active
 * @property CarbonImmutable|null $deactivated_at
 * @property CarbonImmutable|null $last_order_at
 * @property CarbonImmutable|null $last_received_at
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Model|null $inventoryable
 */
final class InventorySupplierLeadtime extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'inventory.owner';

    protected $fillable = [
        'inventoryable_type',
        'inventoryable_id',
        'supplier_id',
        'lead_time_days',
        'lead_time_variance_days',
        'minimum_order_quantity',
        'order_multiple',
        'unit_cost_minor',
        'currency',
        'is_primary',
        'is_active',
        'deactivated_at',
        'last_order_at',
        'last_received_at',
        'metadata',
    ];

    public function getAuditInclude(): array
    {
        return [
            'inventoryable_type',
            'inventoryable_id',
            'supplier_id',
            'lead_time_days',
            'lead_time_variance_days',
            'minimum_order_quantity',
            'order_multiple',
            'unit_cost_minor',
            'currency',
            'is_primary',
            'is_active',
            'last_order_at',
            'last_received_at',
            'metadata',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (InventorySupplierLeadtime $leadtime): void {
            if (! InventoryOwnerScope::isEnabled()) {
                return;
            }

            InventoryOwnerWriteGuard::assertSaving($leadtime, null, 'Inventory supplier leadtime');

            $owner = InventoryOwnerScope::resolveOwner();

            if ($leadtime->owner_type === null xor $leadtime->owner_id === null) {
                throw new AuthorizationException('Owner fields must be both set or both null.');
            }

            if ($owner === null) {
                if ($leadtime->owner_type !== null || $leadtime->owner_id !== null) {
                    throw new AuthorizationException('Cannot write owned supplier leadtimes without an owner context.');
                }
            }

            $referencesPermittedGlobal = false;

            if ($leadtime->getAttribute('inventoryable_type') !== null || $leadtime->getAttribute('inventoryable_id') !== null) {
                $inventoryable = $leadtime->inventoryable;

                if (! $inventoryable instanceof Model) {
                    throw new AuthorizationException('Invalid inventoryable for supplier leadtime in current owner context.');
                }

                InventoryOwnerWriteGuard::assertReferencedOwner($inventoryable, 'Inventory leadtime inventoryable');

                /** @var string|null $inventoryableOwnerType */
                $inventoryableOwnerType = $inventoryable->getAttribute('owner_type');
                /** @var int|string|null $inventoryableOwnerId */
                $inventoryableOwnerId = $inventoryable->getAttribute('owner_id');

                if ($inventoryableOwnerType !== null && $inventoryableOwnerId !== null) {
                    $leadtime->owner_type = $inventoryableOwnerType;
                    $leadtime->owner_id = $inventoryableOwnerId;

                    return;
                }

                $referencesPermittedGlobal = true;
            }

            if (! OwnerScopeConfigFactory::fromConfig('inventory.owner')->autoAssignOnCreate) {
                InventoryOwnerWriteGuard::assertOwnerResolved($leadtime, 'Inventory supplier leadtime', $referencesPermittedGlobal);

                return;
            }

            if ($leadtime->owner_type !== null || $leadtime->owner_id !== null) {
                return;
            }

            if ($owner === null) {
                return;
            }

            $leadtime->assignOwner($owner);
        });
    }

    public function getTable(): string
    {
        return config('inventory.database.tables.supplier_leadtimes', 'inventory_supplier_leadtimes');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function inventoryable(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeForModel(Builder $query, Model $model): Builder
    {
        return $query->where('inventoryable_type', $model->getMorphClass())
            ->where('inventoryable_id', $model->getKey());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->whereNull('deactivated_at');
    }

    public function scopePrimary(Builder $query): Builder
    {
        return $query->where('is_primary', true);
    }

    public function scopeOrderedByLeadTime(Builder $query): Builder
    {
        return $query->orderBy('lead_time_days', 'asc');
    }

    public function scopeOrderedByCost(Builder $query): Builder
    {
        return $query->orderBy('unit_cost_minor', 'asc');
    }

    /**
     * Get maximum lead time including variance.
     */
    public function maxLeadTimeDays(): int
    {
        return $this->lead_time_days + $this->lead_time_variance_days;
    }

    /**
     * Get minimum lead time (optimistic).
     */
    public function minLeadTimeDays(): int
    {
        return max(1, $this->lead_time_days - $this->lead_time_variance_days);
    }

    /**
     * Round up quantity to order multiple.
     */
    public function roundToOrderMultiple(int $quantity): int
    {
        if ($quantity < 0) {
            throw new InvalidArgumentException('Order quantity must be non-negative.');
        }

        $quantity = max($quantity, $this->minimum_order_quantity);
        $multiple = max(1, $this->order_multiple);
        $remainder = $quantity % $multiple;
        $increment = $remainder === 0 ? 0 : $multiple - $remainder;

        if ($quantity > PHP_INT_MAX - $increment) {
            throw new OverflowException('Rounded order quantity exceeds the integer range.');
        }

        return $quantity + $increment;
    }

    /**
     * Calculate order cost.
     */
    public function calculateOrderCost(int $quantity): ?int
    {
        if ($this->unit_cost_minor === null) {
            return null;
        }

        $rounded = $this->roundToOrderMultiple($quantity);

        if ($this->unit_cost_minor < 0) {
            throw new InvalidArgumentException('Supplier unit cost must be non-negative.');
        }

        if ($this->unit_cost_minor > 0 && $rounded > intdiv(PHP_INT_MAX, $this->unit_cost_minor)) {
            throw new OverflowException('Supplier order cost exceeds the integer range.');
        }

        return $rounded * $this->unit_cost_minor;
    }

    protected function casts(): array
    {
        return [
            'lead_time_days' => 'integer',
            'lead_time_variance_days' => 'integer',
            'minimum_order_quantity' => 'integer',
            'order_multiple' => 'integer',
            'unit_cost_minor' => 'integer',
            'is_primary' => 'boolean',
            'is_active' => 'boolean',
            'deactivated_at' => 'immutable_datetime',
            'last_order_at' => 'immutable_datetime',
            'last_received_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    protected function getActivityLogName(): string
    {
        return 'inventory';
    }

    protected static function newFactory(): InventorySupplierLeadtimeFactory
    {
        return InventorySupplierLeadtimeFactory::new();
    }
}
