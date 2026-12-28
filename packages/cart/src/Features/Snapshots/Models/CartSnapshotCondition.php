<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\Snapshots\Models;

use AIArmada\Cart\Database\Factories\CartSnapshotConditionFactory;
use AIArmada\Cart\Support\CartMoney;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Normalized CartCondition model for performance and searchability
 *
 * This model is readonly and only updated via cart events
 * to maintain data consistency with the cart package.
 *
 * @property string $cart_id
 * @property string|null $cart_item_id
 * @property string $name
 * @property string $type
 * @property string $target
 * @property array<mixed>|null $target_definition
 * @property string $value
 * @property int $order
 * @property array<mixed>|null $attributes
 * @property string|null $item_id
 * @property string|null $operator
 * @property bool $is_charge
 * @property bool $is_dynamic
 * @property bool $is_discount
 * @property bool $is_percentage
 * @property bool $is_global
 * @property string|null $parsed_value
 * @property array<mixed>|null $rules
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class CartSnapshotCondition extends Model
{
    /** @use HasFactory<CartSnapshotConditionFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Indicates if the model should be timestamped.
     */
    public $timestamps = true;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'cart_id',
        'cart_item_id',
        'name',
        'type',
        'target',
        'target_definition',
        'value',
        'order',
        'attributes',
        'item_id',
        'operator',
        'is_charge',
        'is_dynamic',
        'is_discount',
        'is_percentage',
        'is_global',
        'parsed_value',
        'rules',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'value' => 'string',
        'parsed_value' => 'string',
        'order' => 'integer',
        'attributes' => 'array',
        'rules' => 'array',
        'target_definition' => 'array',
        'is_charge' => 'boolean',
        'is_dynamic' => 'boolean',
        'is_discount' => 'boolean',
        'is_percentage' => 'boolean',
        'is_global' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    protected static function newFactory(): Factory
    {
        return CartSnapshotConditionFactory::new();
    }

    public function getTable(): string
    {
        return (string) config('cart.database.tables.snapshot_conditions', 'cart_snapshot_conditions');
    }

    /**
     * Get the cart that owns this condition.
     *
     * @return BelongsTo<CartSnapshot, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(CartSnapshot::class, 'cart_id');
    }

    /**
     * Get the cart item this condition applies to (if item-level).
     *
     * @return BelongsTo<CartSnapshotItem, $this>
     */
    public function cartItem(): BelongsTo
    {
        return $this->belongsTo(CartSnapshotItem::class, 'cart_item_id');
    }

    /**
     * Check if this is a cart-level condition.
     */
    public function isCartLevel(): bool
    {
        return $this->cart_item_id === null && $this->item_id === null;
    }

    /**
     * Check if this is an item-level condition.
     */
    public function isItemLevel(): bool
    {
        return $this->cart_item_id !== null || $this->item_id !== null;
    }

    /**
     * Check if condition is a discount.
     */
    public function isDiscount(): bool
    {
        return $this->type === 'discount' || (bool) $this->is_discount;
    }

    /**
     * Check if condition is a tax.
     */
    public function isTax(): bool
    {
        return $this->type === 'tax';
    }

    /**
     * Check if condition is a fee.
     */
    public function isFee(): bool
    {
        return in_array($this->type, ['fee', 'surcharge'], true);
    }

    /**
     * Check if condition is shipping.
     */
    public function isShipping(): bool
    {
        return $this->type === 'shipping';
    }

    /**
     * Check if value is a percentage.
     */
    public function isPercentage(): bool
    {
        return str_contains($this->value, '%');
    }

    /**
     * Get the condition level label.
     */
    public function getLevelAttribute(): string
    {
        return $this->isItemLevel() ? 'Item' : 'Cart';
    }

    /**
     * Get formatted value for display.
     */
    public function getFormattedValueAttribute(): string
    {
        if ($this->isPercentage()) {
            return $this->value;
        }

        $rawValue = $this->value;
        $normalized = mb_ltrim($rawValue, '+');
        $formatted = CartMoney::formatMinor(
            $this->fixedValueToMinor($normalized),
            $this->resolveCurrency(),
        );

        return str_starts_with($rawValue, '+')
            ? '+' . $formatted
            : $formatted;
    }

    /**
     * Convert the condition's decimal major-unit display syntax to minor units.
     * Integer strings already represent minor units; decimal strings use the
     * configured cart rounding mode.
     */
    private function fixedValueToMinor(string $value): int
    {
        if (! str_contains($value, '.')) {
            return (int) $value;
        }

        return CartMoney::minorFromDecimal($value, $this->resolveCurrency());
    }

    /**
     * Get attributes count.
     */
    public function getAttributesCountAttribute(): int
    {
        $attributes = $this->getAttribute('attributes');

        return is_array($attributes) ? count($attributes) : 0;
    }

    /**
     * Scope to filter by cart instance.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function instance(Builder $query, string $instance): void
    {
        $query->whereHas('cart', function ($q) use ($instance): void {
            $q->where('instance', $instance);
        });
    }

    /**
     * Scope to filter by cart identifier.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function byIdentifier(Builder $query, string $identifier): void
    {
        $query->whereHas('cart', function ($q) use ($identifier): void {
            $q->where('identifier', $identifier);
        });
    }

    /**
     * Scope to filter by condition type.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function byType(Builder $query, string $type): void
    {
        $query->where('type', $type);
    }

    /**
     * Scope to filter by condition target.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function byTarget(Builder $query, string $target): void
    {
        $query->where('target', $target);
    }

    /**
     * Scope to get cart-level conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function cartLevel(Builder $query): void
    {
        $query->whereNull('cart_item_id')->whereNull('item_id');
    }

    /**
     * Scope to get item-level conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function itemLevel(Builder $query): void
    {
        $query->where(function ($q): void {
            $q->whereNotNull('cart_item_id')->orWhereNotNull('item_id');
        });
    }

    /**
     * Scope to get discount conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function discounts(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->where('is_discount', true)->orWhere('type', 'discount');
        });
    }

    /**
     * Scope to get tax conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function taxes(Builder $query): void
    {
        $query->where('type', 'tax');
    }

    /**
     * Scope to get fee conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function fees(Builder $query): void
    {
        $query->whereIn('type', ['fee', 'surcharge']);
    }

    /**
     * Scope to get shipping conditions.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function shipping(Builder $query): void
    {
        $query->where('type', 'shipping');
    }

    private function resolveCurrency(): string
    {
        return CartMoney::currency($this->cart?->currency);
    }
}
