<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Models;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Concerns\InteractsWithPaymentBehavior;
use AIArmada\CashierChip\Concerns\Prorates;
use AIArmada\CashierChip\Database\Factories\SubscriptionItemFactory;
use AIArmada\CashierChip\Features\Subscriptions\Actions\UpdateSubscriptionItems;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Override;

/**
 * @property string $id
 * @property string $subscription_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $chip_id
 * @property string|null $chip_product
 * @property string|null $chip_price
 * @property int|null $quantity
 * @property int|null $unit_amount
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Subscription|null $subscription
 */
class SubscriptionItem extends Model
{
    /** @use HasFactory<SubscriptionItemFactory> */
    use HasFactory;

    use HasOwner {
        scopeForOwner as private scopeForOwnerUsingTrait;
    }
    use HasOwnerScopeConfig;
    use HasUuids;
    use InteractsWithPaymentBehavior;
    use Prorates;

    protected static string $ownerScopeConfigKey = 'cashier-chip.owner';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'subscription_id',
        'chip_product',
        'chip_price',
        'quantity',
    ];

    #[Override]
    public function getTable(): string
    {
        $tables = config('cashier-chip.database.tables', []);
        $prefix = config('cashier-chip.database.table_prefix', 'cashier_chip_');

        return $tables['subscription_items'] ?? $prefix . 'subscription_items';
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        /** @var class-string<Subscription> $model */
        $model = Cashier::$subscriptionModel;

        return $this->belongsTo($model, 'subscription_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    final public function scopeForOwner(Builder $query, Model | string | null $owner = OwnerContext::CURRENT, ?bool $includeGlobal = null): Builder
    {
        if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
            return $query;
        }

        if ($owner === OwnerContext::CURRENT) {
            $owner = $this->resolveOwner();
            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                sprintf('%s requires an owner context or explicit global context.', self::class),
            );
        } elseif (is_string($owner)) {
            throw new InvalidArgumentException('Owner must be an Eloquent model, null, or omitted.');
        }

        $includeGlobal ??= OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->includeGlobal;

        return $this->scopeForOwnerUsingTrait($query, $owner, $includeGlobal);
    }

    protected static function booted(): void
    {
        static::creating(function (self $item): void {
            if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
                return;
            }

            if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->autoAssignOnCreate) {
                return;
            }

            $currentOwner = $item->resolveOwner();

            if ($currentOwner === null) {
                throw new AuthorizationException('Owner context is required to create subscription items when owner scoping is enabled.');
            }

            $subscription = $item->subscription;

            if ($item->relationLoaded('subscription') && $subscription?->hasOwner()) {
                if (! $subscription->belongsToOwner($currentOwner)) {
                    throw new AuthorizationException('Cross-tenant subscription item write blocked.');
                }

                $item->owner_type = $subscription->owner_type;
                $item->owner_id = $subscription->owner_id;

                return;
            }

            $subscriptionId = $item->getAttribute('subscription_id');

            if ($subscriptionId !== null) {
                /** @var class-string<Subscription> $subscriptionModel */
                $subscriptionModel = Cashier::$subscriptionModel;

                /** @var Builder<Subscription> $subscriptionQuery */
                $subscriptionQuery = $subscriptionModel::query()
                    ->forOwner($currentOwner)
                    ->select(['id', 'owner_type', 'owner_id'])
                    ->whereKey($subscriptionId);

                $subscription = $subscriptionQuery->first();

                if ($subscription === null) {
                    throw new AuthorizationException('Cross-tenant subscription item write blocked.');
                }

                if ($subscription->hasOwner() && ! $subscription->belongsToOwner($currentOwner)) {
                    throw new AuthorizationException('Cross-tenant subscription item write blocked.');
                }

                $item->owner_type = $subscription->owner_type;
                $item->owner_id = $subscription->owner_id;

                return;
            }

            if (! $item->hasOwner()) {
                $item->assignOwner($currentOwner);
            }
        });
    }

    protected function resolveOwner(): ?Model
    {
        return OwnerContext::resolve();
    }

    /**
     * @return $this
     */
    public function incrementQuantity(int $count = 1): static
    {
        $this->updateQuantity($this->quantity + $count);

        return $this;
    }

    /**
     * @return $this
     */
    public function decrementQuantity(int $count = 1): static
    {
        $this->updateQuantity(max(1, $this->quantity - $count));

        return $this;
    }

    /**
     * @return $this
     */
    public function updateQuantity(int $quantity): static
    {
        app(UpdateSubscriptionItems::class)->updateItemQuantity($this, $quantity);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return $this
     */
    public function swap(string $price, array $options = []): static
    {
        app(UpdateSubscriptionItems::class)->swapItem($this, $price, $options);

        return $this;
    }

    public function onTrial(): bool
    {
        return $this->subscription?->onTrial() ?? false;
    }

    public function onGracePeriod(): bool
    {
        return $this->subscription?->onGracePeriod() ?? false;
    }

    /**
     * Get the total amount for this item (unit_amount * quantity).
     */
    public function totalAmount(): int
    {
        $amount = $this->unit_amount ?? 0;
        $quantity = $this->quantity ?? 1;

        if ($amount < 0 || $quantity < 1 || $amount > intdiv(PHP_INT_MAX, $quantity)) {
            throw new InvalidArgumentException('Subscription item total exceeds the supported range.');
        }

        return $amount * $quantity;
    }

    /**
     * @return Factory<SubscriptionItem>
     */
    protected static function newFactory(): Factory
    {
        return SubscriptionItemFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_amount' => 'integer',
        ];
    }
}
