<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\LiveCart\Models;

use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Models\CartItem;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Cart Eloquent Model for database persistence.
 *
 * This model provides an Eloquent interface to cart data stored in the database.
 * It works alongside the Cart value object and DatabaseStorage for hybrid access patterns.
 *
 * @property string $id
 * @property string $identifier
 * @property string $instance
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property array<string, mixed>|null $items
 * @property array<string, mixed>|null $conditions
 * @property array<string, mixed>|null $metadata
 * @property int $version
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $expired_at
 * @property CarbonImmutable|null $checked_out_at
 * @property CarbonImmutable|null $abandoned_at
 * @property string|null $merged_into_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read CartCollection<int, CartItem> $cartItems
 * @property-read CartConditionCollection<int, CartCondition> $cartConditions
 */
final class CartModel extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'cart.owner';

    public static function ownerScopingEnabled(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('cart.owner')->enabled;
    }

    public static function resolveCurrentOwner(): ?Model
    {
        if (! self::ownerScopingEnabled()) {
            return null;
        }

        /** @var Model|null $owner */
        $owner = OwnerContext::resolve();

        return $owner;
    }

    public static function hasExplicitGlobalOwnerContext(): bool
    {
        return self::ownerScopingEnabled() && OwnerContext::isExplicitGlobal();
    }

    /**
     * @param  Builder<CartModel>  $query
     * @return Builder<CartModel>
     */
    public function scopeForOwner(Builder $query, Model | string | null $owner = OwnerContext::CURRENT, bool $includeGlobal = false): Builder
    {
        if (! self::ownerScopingEnabled()) {
            return $query;
        }

        if ($owner === OwnerContext::CURRENT) {
            $owner = self::resolveCurrentOwner();

            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                self::class . ' requires an owner context or explicit global context.',
            );
        }

        if (is_string($owner)) {
            throw new InvalidArgumentException('Owner must be an Eloquent model, null, or omitted.');
        }

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            self::class . ' requires an owner context or explicit global context.',
        );

        /** @var Builder<CartModel> $scoped */
        $scoped = $this->baseScopeForOwner($query, $owner, $includeGlobal);

        return $scoped;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'identifier',
        'instance',
        'items',
        'conditions',
        'metadata',
        'version',
        'expires_at',
        'expired_at',
        'checked_out_at',
        'abandoned_at',
        'merged_into_id',
    ];

    protected $table = 'carts';

    /**
     * Get items as a CartCollection of CartItem objects.
     *
     * @return CartCollection<int, CartItem>
     */
    public function getCartItemsAttribute(): CartCollection
    {
        $items = $this->items ?? [];
        $cartItems = [];

        foreach ($items as $itemData) {
            if (is_array($itemData)) {
                $cartItems[] = CartItem::fromArray($itemData);
            }
        }

        return new CartCollection($cartItems);
    }

    /**
     * Get conditions as a CartConditionCollection.
     *
     * @return CartConditionCollection<int, CartCondition>
     */
    public function getCartConditionsAttribute(): CartConditionCollection
    {
        $conditions = $this->conditions ?? [];
        $cartConditions = [];

        foreach ($conditions as $conditionData) {
            if (is_array($conditionData)) {
                $cartConditions[] = CartCondition::fromArray($conditionData);
            }
        }

        return new CartConditionCollection($cartConditions);
    }

    public function isExpired(): bool
    {
        if ($this->expired_at !== null) {
            return true;
        }

        if ($this->expires_at === null) {
            return false;
        }

        return CarbonImmutable::now()->isAfter($this->expires_at);
    }

    public function isConverted(): bool
    {
        return $this->checked_out_at !== null;
    }

    public function isAbandoned(): bool
    {
        return $this->abandoned_at !== null;
    }

    public function isMerged(): bool
    {
        return $this->merged_into_id !== null;
    }

    public function isEmpty(): bool
    {
        return empty($this->items);
    }

    public function getItemCount(): int
    {
        return count($this->items ?? []);
    }

    public function getTotalQuantity(): int
    {
        $items = $this->items ?? [];
        $total = 0;

        foreach ($items as $item) {
            if (is_array($item) && isset($item['quantity'])) {
                $total += (int) $item['quantity'];
            }
        }

        return $total;
    }

    public function getMetadataValue(string $key, mixed $default = null): mixed
    {
        return $this->metadata[$key] ?? $default;
    }

    protected static function booted(): void {}

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'conditions' => 'array',
            'metadata' => 'array',
            'version' => 'integer',
            'expires_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
            'checked_out_at' => 'immutable_datetime',
            'abandoned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Scope to filter by identifier.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function forIdentifier(Builder $query, string $identifier): void
    {
        $query->where('identifier', $identifier);
    }

    /**
     * Scope to filter by instance.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function forInstance(Builder $query, string $instance): void
    {
        $query->where('instance', $instance);
    }

    /**
     * Scope to find by identifier and instance.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function forCart(Builder $query, string $identifier, string $instance): void
    {
        $query->where('identifier', $identifier)
            ->where('instance', $instance);
    }

    /**
     * Scope to filter expired carts.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function expired(Builder $query): void
    {
        $query->where(function (Builder $q): void {
            $q->whereNotNull('expired_at')
                ->orWhere(function (Builder $q2): void {
                    $q2->whereNotNull('expires_at')
                        ->where('expires_at', '<', CarbonImmutable::now());
                });
        });
    }

    /**
     * Scope to filter non-expired carts.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notExpired(Builder $query): void
    {
        $query->whereNull('expired_at')
            ->where(function (Builder $q): void {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', CarbonImmutable::now());
            });
    }

    /**
     * Scope to filter converted carts.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function converted(Builder $query): void
    {
        $query->whereNotNull('checked_out_at');
    }

    /**
     * Scope to filter abandoned carts.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function abandoned(Builder $query): void
    {
        $query->whereNotNull('abandoned_at');
    }

    /**
     * Scope to filter non-empty carts.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withItems(Builder $query): void
    {
        $query->whereNotNull('items')
            ->whereRaw("items NOT IN ('[]'::jsonb, '{}'::jsonb, 'null'::jsonb)");
    }

    /**
     * Scope to filter carts inactive for specified minutes.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inactiveFor(Builder $query, int $minutes): void
    {
        $threshold = CarbonImmutable::now()->subMinutes($minutes);
        $query->where('updated_at', '<', $threshold);
    }

    /**
     * Scope to order by most recent activity.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function recentActivity(Builder $query): void
    {
        $query->orderByDesc('updated_at');
    }
}
