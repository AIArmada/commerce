<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use AIArmada\Inventory\Database\Factories\InventoryBatchFactory;
use AIArmada\Inventory\Enums\BatchStatus;
use AIArmada\Inventory\Features\Reservations\Api\ActiveAllocationCount;
use AIArmada\Inventory\Features\Reservations\Api\ReservationsApi;
use AIArmada\Inventory\Features\Stock\Api\LocationVisibility;
use AIArmada\Inventory\Features\Stock\Api\MovementReferences;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Inventory\Features\Traceability\Actions\RestoreInventoryBatchFromAudit;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Models\Audit;

/**
 * @property string $id
 * @property string $inventoryable_type
 * @property string $inventoryable_id
 * @property string $batch_number
 * @property string|null $lot_number
 * @property string|null $supplier_batch_number
 * @property string $location_id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property int $quantity_received
 * @property int $quantity_on_hand
 * @property int $quantity_reserved
 * @property CarbonImmutable|null $manufactured_at
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $expires_at
 * @property string $status
 * @property int|null $unit_cost_minor
 * @property string $currency
 * @property string|null $supplier_id
 * @property string|null $purchase_order_number
 * @property string|null $quarantine_reason
 * @property CarbonImmutable|null $quarantined_at
 * @property string|null $recall_reason
 * @property CarbonImmutable|null $recalled_at
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read int $available
 * @property-read int $quantity
 * @property-read int $available_quantity
 * @property-read bool $is_expired
 * @property-read int|null $days_until_expiry
 * @property-read Model $location
 * @property-read Model $inventoryable
 * @property-read Collection<int, Model> $movements
 * @property-read Collection<int, Model> $allocations
 */
final class InventoryBatch extends Model implements Auditable
{
    use HasCommerceAudit;

    /** @use HasFactory<InventoryBatchFactory> */
    use HasFactory;

    use HasOwner;
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey;
    use HasUuids;
    use LogsCommerceActivity;

    protected $table = 'inventory_batches';

    protected static string $ownerScopeConfigKey = 'inventory.owner';

    /** @var list<string> */
    protected $hidden = [
        'owner_scope',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'inventoryable_type',
        'inventoryable_id',
        'batch_number',
        'lot_number',
        'supplier_batch_number',
        'location_id',
        'quantity_received',
        'quantity_on_hand',
        'quantity_reserved',
        'manufactured_at',
        'received_at',
        'expires_at',
        'status',
        'unit_cost_minor',
        'currency',
        'supplier_id',
        'purchase_order_number',
        'quarantine_reason',
        'quarantined_at',
        'recall_reason',
        'recalled_at',
        'metadata',
    ];

    /** @param Audit $audit */
    public function restoreToAuditState($audit, bool $old = true): bool
    {
        return app(RestoreInventoryBatchFromAudit::class)->handle($this, $audit, $old);
    }

    public function inventoryable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(app(ReservationsApi::class)->inventoryAllocationModelClass(), 'batch_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(app(StockApi::class)->inventoryLocationModelClass(), 'location_id');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(app(StockApi::class)->inventoryMovementModelClass(), 'batch_id');
    }

    public function hasTraceabilityReferences(): bool
    {
        return app(ActiveAllocationCount::class)->referencesBatch((string) $this->getKey())
            || app(MovementReferences::class)->referencesBatch((string) $this->getKey())
            || InventorySerial::query()->withoutGlobalScopes()->where('batch_id', $this->getKey())->exists();
    }

    public function getAvailableAttribute(): int
    {
        return max(0, $this->quantity_on_hand - $this->quantity_reserved);
    }

    public function getIsExpiredAttribute(): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        return $this->expires_at->lte(CarbonImmutable::now());
    }

    public function getDaysUntilExpiryAttribute(): ?int
    {
        if ($this->expires_at === null) {
            return null;
        }

        return (int) CarbonImmutable::now()->diffInDays($this->expires_at, false);
    }

    public function isExpired(): bool
    {
        return $this->is_expired;
    }

    public function daysUntilExpiry(): ?int
    {
        return $this->days_until_expiry;
    }

    public function getStatusEnum(): BatchStatus
    {
        return BatchStatus::from($this->status);
    }

    public function canAllocate(): bool
    {
        return $this->getStatusEnum()->isAllocatable()
            && ! $this->is_expired
            && $this->available > 0;
    }

    public function isExpiringSoon(int $days = 30): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        $now = CarbonImmutable::now();

        return $this->expires_at->gt($now) && $this->expires_at->lte($now->addDays($days));
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithStatus(Builder $query, BatchStatus $status): Builder
    {
        return $query->where('status', $status->value);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', BatchStatus::Active->value);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAllocatable(Builder $query): Builder
    {
        return $query->where('status', BatchStatus::Active->value)
            ->where(function (Builder $q): void {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', CarbonImmutable::now());
            })
            ->whereRaw('(quantity_on_hand - quantity_reserved) > 0');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExpiringSoon(Builder $query, int $days = 30): Builder
    {
        return $query->whereNotNull('expires_at')
            ->where('expires_at', '>', $now = CarbonImmutable::now())
            ->where('expires_at', '<=', $now->addDays($days));
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->whereNotNull('expires_at')
            ->where('expires_at', '<=', CarbonImmutable::now());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFefo(Builder $query): Builder
    {
        return $query->orderByRaw('expires_at ASC NULLS LAST')
            ->orderBy('received_at');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFifo(Builder $query): Builder
    {
        return $query->orderBy('received_at');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAtLocation(Builder $query, string $locationId): Builder
    {
        return $query->where('location_id', $locationId);
    }

    protected static function booted(): void
    {
        static::saving(function (InventoryBatch $batch): void {
            if (! InventoryOwnerScope::isEnabled()) {
                return;
            }

            $location = app(LocationVisibility::class)->writableOwner($batch->location_id);

            if ($location === null) {
                throw new AuthorizationException('Invalid location for current owner context.');
            }

            if (($batch->owner_type !== null || $batch->owner_id !== null)
                && ($batch->owner_type !== $location['owner_type'] || $batch->owner_id !== $location['owner_id'])) {
                throw new AuthorizationException('Owner mismatch between inventory batch and location.');
            }

            $batch->owner_type = $location['owner_type'];
            $batch->owner_id = $location['owner_id'];
        });

        self::deleting(function (InventoryBatch $batch): bool {
            $record = InventoryOwnerScope::forMutation(self::query())->whereKey($batch->getKey())->firstOrFail();

            return $record->quantity_reserved === 0
                && ! $record->hasTraceabilityReferences();
        });
    }

    protected static function newFactory(): InventoryBatchFactory
    {
        return InventoryBatchFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity_received' => 'integer',
            'quantity_on_hand' => 'integer',
            'quantity_reserved' => 'integer',
            'unit_cost_minor' => 'integer',
            'manufactured_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'quarantined_at' => 'immutable_datetime',
            'recalled_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }
}
