<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Inventory\Database\Factories\InventoryMovementFactory;
use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Features\Stock\Actions\RestoreInventoryMovementFromAudit;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Foundation\Auth\User;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Models\Audit;

/**
 * @property string $id
 * @property string $inventoryable_type
 * @property string $inventoryable_id
 * @property string|null $from_location_id
 * @property string|null $to_location_id
 * @property string|null $batch_id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property int $quantity
 * @property int|null $quantity_before
 * @property int|null $quantity_after
 * @property string $type
 * @property string|null $reason
 * @property string|null $reference
 * @property string|null $user_id
 * @property string|null $note
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read int $count
 * @property-read int $movement_count
 * @property-read int $total_quantity
 * @property-read int $total_quantity_moved
 * @property-read float $avg_quantity
 * @property-read CarbonImmutable|null $last_occurred_at
 * @property-read InventoryLocation|null $fromLocation
 * @property-read InventoryLocation|null $toLocation
 * @property-read Model $inventoryable
 * @property-read Model|null $batch
 * @property-read User|null $user
 */
final class InventoryMovement extends Model implements Auditable
{
    use HasCommerceAudit;

    /** @use HasFactory<InventoryMovementFactory> */
    use HasFactory;

    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected $table = 'inventory_movements';

    protected static string $ownerScopeConfigKey = 'inventory.owner';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'inventoryable_type',
        'inventoryable_id',
        'from_location_id',
        'to_location_id',
        'batch_id',
        'quantity',
        'quantity_before',
        'quantity_after',
        'type',
        'reason',
        'reference',
        'user_id',
        'note',
        'occurred_at',
    ];

    /** @param Audit $audit */
    public function restoreToAuditState($audit, bool $old = true): bool
    {
        return app(RestoreInventoryMovementFromAudit::class)->handle($this, $audit, $old);
    }

    public function inventoryable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<InventoryLocation, $this>
     */
    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'from_location_id');
    }

    /**
     * @return BelongsTo<InventoryLocation, $this>
     */
    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'to_location_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(app(TraceabilityApi::class)->inventoryBatchModelClass(), 'batch_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        /** @var class-string<User> $userModel */
        $userModel = config('auth.providers.users.model');

        return $this->belongsTo($userModel);
    }

    public function getMovementType(): MovementType
    {
        return MovementType::from($this->type);
    }

    public function isReceipt(): bool
    {
        return $this->type === MovementType::Receipt->value;
    }

    public function isShipment(): bool
    {
        return $this->type === MovementType::Shipment->value;
    }

    public function isTransfer(): bool
    {
        return $this->type === MovementType::Transfer->value;
    }

    public function isAdjustment(): bool
    {
        return $this->type === MovementType::Adjustment->value;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfType(Builder $query, MovementType $type): Builder
    {
        return $query->where('type', $type->value);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForReference(Builder $query, string $reference): Builder
    {
        return $query->where('reference', $reference);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAtLocation(Builder $query, string $locationId): Builder
    {
        return $query->where(function ($q) use ($locationId): void {
            $q->where('from_location_id', $locationId)
                ->orWhere('to_location_id', $locationId);
        });
    }

    protected static function newFactory(): InventoryMovementFactory
    {
        return InventoryMovementFactory::new();
    }

    protected static function booted(): void
    {
        static::saving(function (InventoryMovement $movement): void {
            if (! InventoryOwnerScope::isEnabled()) {
                return;
            }

            $fromOwnerType = null;
            $fromOwnerId = null;
            if ($movement->from_location_id !== null) {
                $fromLocation = InventoryOwnerScope::forMutation(InventoryLocation::query())
                    ->whereKey($movement->from_location_id)
                    ->first();

                if ($fromLocation === null) {
                    throw new AuthorizationException('Invalid from_location_id for current owner context.');
                }

                $fromOwnerType = $fromLocation->owner_type;
                $fromOwnerId = $fromLocation->owner_id;
            }

            $toOwnerType = null;
            $toOwnerId = null;
            if ($movement->to_location_id !== null) {
                $toLocation = InventoryOwnerScope::forMutation(InventoryLocation::query())
                    ->whereKey($movement->to_location_id)
                    ->first();

                if ($toLocation === null) {
                    throw new AuthorizationException('Invalid to_location_id for current owner context.');
                }

                $toOwnerType = $toLocation->owner_type;
                $toOwnerId = $toLocation->owner_id;
            }

            if ($movement->from_location_id !== null && $movement->to_location_id !== null
                && ($fromOwnerType !== $toOwnerType || (string) $fromOwnerId !== (string) $toOwnerId)) {
                throw new AuthorizationException('Cross-owner inventory movements are not allowed.');
            }

            $resolvedOwnerType = $movement->from_location_id !== null ? $fromOwnerType : $toOwnerType;
            $resolvedOwnerId = $movement->from_location_id !== null ? $fromOwnerId : $toOwnerId;

            if (($movement->owner_type !== null || $movement->owner_id !== null)
                && ($movement->owner_type !== $resolvedOwnerType || $movement->owner_id !== $resolvedOwnerId)) {
                throw new AuthorizationException('Owner mismatch for inventory movement.');
            }

            $movement->owner_type = $resolvedOwnerType;
            $movement->owner_id = $resolvedOwnerId;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'quantity_before' => 'integer',
            'quantity_after' => 'integer',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function getLoggableAttributes(): array
    {
        return [
            'inventoryable_type',
            'inventoryable_id',
            'from_location_id',
            'to_location_id',
            'batch_id',
            'quantity',
            'type',
            'reason',
            'reference',
            'user_id',
        ];
    }

    protected function getActivityLogName(): string
    {
        return 'inventory';
    }
}
