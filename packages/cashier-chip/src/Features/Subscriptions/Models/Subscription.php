<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Models;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Billing\Coupon;
use AIArmada\CashierChip\Billing\CustomerOwnerResolver;
use AIArmada\CashierChip\Billing\Discount;
use AIArmada\CashierChip\Billing\SubscriptionRecord;
use AIArmada\CashierChip\Concerns\HandlesPaymentFailures;
use AIArmada\CashierChip\Concerns\InteractsWithPaymentBehavior;
use AIArmada\CashierChip\Concerns\Prorates;
use AIArmada\CashierChip\Data\BillingCycle;
use AIArmada\CashierChip\Database\Factories\SubscriptionFactory;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Exceptions\InvalidCoupon;
use AIArmada\CashierChip\Exceptions\InvalidCustomer;
use AIArmada\CashierChip\Exceptions\SubscriptionUpdateFailure;
use AIArmada\CashierChip\Features\Subscriptions\Actions\UpdateSubscriptionDiscount;
use AIArmada\CashierChip\Features\Subscriptions\Actions\UpdateSubscriptionItems;
use AIArmada\CashierChip\Features\Subscriptions\Actions\UpdateSubscriptionLifecycle;
use AIArmada\CashierChip\Invoice\Invoice;
use AIArmada\CashierChip\Payment\Payment;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * CHIP Subscription Model
 *
 * Unlike Stripe, CHIP doesn't have native subscription management.
 * This model manages subscriptions locally with CHIP recurring tokens for payment.
 *
 * @property string $id
 * @property string $billable_type
 * @property string $billable_id
 * @property string $type
 * @property string $chip_id
 * @property SubscriptionStatus $chip_status
 * @property string|null $chip_price
 * @property int|null $quantity
 * @property string|null $recurring_token
 * @property string $billing_interval
 * @property int $billing_interval_count
 * @property CarbonImmutable|null $trial_ends_at
 * @property CarbonImmutable|null $next_billing_at
 * @property CarbonImmutable|null $ends_at
 * @property CarbonImmutable|null $canceled_at
 * @property CarbonImmutable|null $paused_at
 * @property CarbonImmutable|null $past_due_at
 * @property CarbonImmutable|null $trial_started_at
 * @property CarbonImmutable|null $renewed_at
 * @property string|null $coupon_id
 * @property int|null $coupon_discount
 * @property string|null $coupon_duration
 * @property CarbonImmutable|null $coupon_applied_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property-read Model&BillableModel $customer
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SubscriptionItem> $items
 * @property-read \Illuminate\Database\Eloquent\Collection<int, RenewalAttempt> $renewalAttempts
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> whereCanceled()
 * @method static \Illuminate\Database\Eloquent\Builder<static> whereNotOnTrial()
 * @method static \Illuminate\Database\Eloquent\Builder<static> whereOnGracePeriod()
 */
class Subscription extends Model implements SubscriptionRecord
{
    use HandlesPaymentFailures;

    /** @use HasFactory<SubscriptionFactory> */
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
    protected $hidden = ['recurring_token'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'billable_type',
        'billable_id',
        'type',
        'chip_id',
        'chip_status',
        'chip_price',
        'quantity',
        'billing_interval',
        'billing_interval_count',
        'trial_ends_at',
        'next_billing_at',
        'ends_at',
        'canceled_at',
        'paused_at',
        'past_due_at',
        'trial_started_at',
        'renewed_at',
        'coupon_id',
        'coupon_discount',
        'coupon_duration',
        'coupon_applied_at',
    ];

    public function getTable(): string
    {
        $tables = config('cashier-chip.database.tables', []);
        $prefix = config('cashier-chip.database.table_prefix', 'cashier_chip_');

        return $tables['subscriptions'] ?? $prefix . 'subscriptions';
    }

    public function user(): MorphTo
    {
        return $this->billable();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function customer(): MorphTo
    {
        return $this->billable();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<SubscriptionItem, $this>
     */
    public function items(): HasMany
    {
        /** @var class-string<SubscriptionItem> $model */
        $model = Cashier::$subscriptionItemModel;

        return $this->hasMany($model, 'subscription_id');
    }

    /**
     * @return HasMany<RenewalAttempt, $this>
     */
    public function renewalAttempts(): HasMany
    {
        return $this->hasMany(RenewalAttempt::class, 'subscription_id');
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

    public function hasMultiplePrices(): bool
    {
        return is_null($this->chip_price);
    }

    public function hasSinglePrice(): bool
    {
        return ! $this->hasMultiplePrices();
    }

    public function hasProduct(string $product): bool
    {
        $this->loadMissing('items');

        return $this->items->contains(function (SubscriptionItem $item) use ($product) {
            return $item->chip_product === $product;
        });
    }

    public function hasPrice(string $price): bool
    {
        if ($this->hasMultiplePrices()) {
            $this->loadMissing('items');

            return $this->items->contains(function (SubscriptionItem $item) use ($price) {
                return $item->chip_price === $price;
            });
        }

        return $this->chip_price === $price;
    }

    /**
     * @throws ModelNotFoundException
     */
    public function findItemOrFail(string $price): SubscriptionItem
    {
        return $this->items()->where('chip_price', $price)->firstOrFail();
    }

    /**
     * Determine if the subscription is active, on trial, or within its grace period.
     */
    public function valid(): bool
    {
        return ! $this->paused() && ($this->active() || $this->onTrial() || $this->onGracePeriod());
    }

    public function incomplete(): bool
    {
        return $this->chip_status === SubscriptionStatus::Incomplete;
    }

    public function scopeWhereIncomplete(Builder $query): void
    {
        $query->where('chip_status', SubscriptionStatus::Incomplete);
    }

    public function scopeIncomplete(Builder $query): void
    {
        $this->scopeWhereIncomplete($query);
    }

    public function pastDue(): bool
    {
        return $this->chip_status === SubscriptionStatus::PastDue;
    }

    public function scopeWherePastDue(Builder $query): void
    {
        $query->where('chip_status', SubscriptionStatus::PastDue);
    }

    public function scopePastDue(Builder $query): void
    {
        $this->scopeWherePastDue($query);
    }

    public function active(): bool
    {
        return ! $this->ended() && ! $this->paused() &&
            (! Cashier::$deactivateIncomplete || $this->chip_status !== SubscriptionStatus::Incomplete) &&
            $this->chip_status !== SubscriptionStatus::IncompleteExpired &&
            (! Cashier::$deactivatePastDue || $this->chip_status !== SubscriptionStatus::PastDue) &&
            $this->chip_status !== SubscriptionStatus::Unpaid;
    }

    public function scopeWhereActive(Builder $query): void
    {
        $query->where(function ($query): void {
            $query->whereNull('ends_at')
                ->orWhere(function ($query): void {
                    $query->whereNotNull('ends_at')
                        ->where('ends_at', '>', CarbonImmutable::now());
                });
        })->where('chip_status', '!=', SubscriptionStatus::IncompleteExpired)
            ->whereNotIn('chip_status', [SubscriptionStatus::Unpaid, SubscriptionStatus::Paused]);

        if (Cashier::$deactivatePastDue) {
            $query->where('chip_status', '!=', SubscriptionStatus::PastDue);
        }

        if (Cashier::$deactivateIncomplete) {
            $query->where('chip_status', '!=', SubscriptionStatus::Incomplete);
        }
    }

    /**
     * Determine if the subscription is recurring and not on trial.
     */
    public function recurring(): bool
    {
        return ! $this->onTrial() && ! $this->canceled();
    }

    public function scopeWhereRecurring(Builder $query): void
    {
        $query
            ->where(function (Builder $query): void {
                $query->whereNull('trial_ends_at')
                    ->orWhere('trial_ends_at', '<=', CarbonImmutable::now());
            })
            ->whereNull('ends_at');
    }

    /**
     * Determine if the subscription is no longer active.
     */
    public function canceled(): bool
    {
        return ! is_null($this->ends_at);
    }

    public function scopeWhereCanceled(Builder $query): void
    {
        $query->whereNotNull('ends_at');
    }

    public function scopeNotCanceled(Builder $query): void
    {
        $query->whereNull('ends_at');
    }

    /**
     * Determine if the subscription has ended and the grace period has expired.
     */
    public function ended(): bool
    {
        return $this->canceled() && ! $this->onGracePeriod();
    }

    public function scopeWhereEnded(Builder $query): void
    {
        $query->whereNotNull('ends_at')
            ->where('ends_at', '<=', CarbonImmutable::now());
    }

    public function trialEnd(): ?CarbonImmutable
    {
        return $this->trial_ends_at;
    }

    public function onTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isFuture();
    }

    public function scopeWhereOnTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', CarbonImmutable::now());
    }

    public function hasExpiredTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isPast();
    }

    public function scopeExpiredTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '<', CarbonImmutable::now());
    }

    public function scopeWhereNotOnTrial(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->whereNull('trial_ends_at')
                ->orWhere('trial_ends_at', '<=', CarbonImmutable::now());
        });
    }

    public function scopeNotOnTrial(Builder $query): void
    {
        $this->scopeWhereNotOnTrial($query);
    }

    /**
     * Determine if the subscription is within its grace period after cancellation.
     */
    public function onGracePeriod(): bool
    {
        return $this->ends_at && $this->ends_at->isFuture();
    }

    public function scopeWhereOnGracePeriod(Builder $query): void
    {
        $query->whereNotNull('ends_at')->where('ends_at', '>', CarbonImmutable::now());
    }

    public function scopeNotOnGracePeriod(Builder $query): void
    {
        $query->whereNull('ends_at')->orWhere('ends_at', '<=', CarbonImmutable::now());
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $this->scopeWhereActive($query);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopePaused(Builder $query): void
    {
        $this->scopeWherePaused($query);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeCanceled(Builder $query): void
    {
        $this->scopeWhereCanceled($query);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeRecurring(Builder $query): void
    {
        $this->scopeWhereRecurring($query);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOnTrial(Builder $query): void
    {
        $this->scopeWhereOnTrial($query);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOnGracePeriod(Builder $query): void
    {
        $this->scopeWhereOnGracePeriod($query);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeEnded(Builder $query): void
    {
        $this->scopeWhereEnded($query);
    }

    /**
     * @return $this
     */
    public function incrementQuantity(int $count = 1, ?string $price = null)
    {
        $this->guardAgainstIncomplete();

        if ($price) {
            $this->findItemOrFail($price)->incrementQuantity($count);

            return $this->refresh();
        }

        $this->guardAgainstMultiplePrices();

        return $this->updateQuantity(((int) $this->quantity) + $count, $price);
    }

    /**
     * @return $this
     */
    public function decrementQuantity(int $count = 1, ?string $price = null)
    {
        $this->guardAgainstIncomplete();

        if ($price) {
            $this->findItemOrFail($price)->decrementQuantity($count);

            return $this->refresh();
        }

        $this->guardAgainstMultiplePrices();

        return $this->updateQuantity(max(1, $this->quantity - $count), $price);
    }

    /**
     * @return $this
     */
    public function updateQuantity(int $quantity, ?string $price = null)
    {
        app(UpdateSubscriptionItems::class)->updateQuantity($this, $quantity, $price);

        return $this;
    }

    /**
     * Force the trial to end immediately.
     *
     * This method must be combined with swap, resume, etc.
     *
     * @return $this
     */
    public function skipTrial()
    {
        $this->trial_ends_at = null;

        return $this;
    }

    /**
     * @return $this
     */
    public function endTrial()
    {
        app(UpdateSubscriptionLifecycle::class)->endTrial($this);

        return $this;
    }

    /**
     * @return $this
     */
    public function extendTrial(CarbonInterface $date)
    {
        app(UpdateSubscriptionLifecycle::class)->extendTrial($this, $date);

        return $this;
    }

    /**
     * @param  string|array<array-key, string|array<string, mixed>>  $prices
     * @param  array<string, mixed>  $options
     * @return $this
     */
    public function swap(string | array $prices, array $options = [])
    {
        app(UpdateSubscriptionItems::class)->swap($this, $prices, $options);

        return $this;
    }

    /**
     * Cancel the subscription at the end of the billing period.
     *
     * @return $this
     */
    public function cancel()
    {
        app(UpdateSubscriptionLifecycle::class)->cancel($this);

        return $this;
    }

    /**
     * @return $this
     */
    public function cancelAt(DateTimeInterface | int $endsAt)
    {
        app(UpdateSubscriptionLifecycle::class)->cancelAt($this, $endsAt);

        return $this;
    }

    /**
     * @return $this
     */
    public function cancelNow()
    {
        $this->markAsCanceled();

        return $this;
    }

    /**
     * @internal
     */
    public function markAsCanceled(): void
    {
        app(UpdateSubscriptionLifecycle::class)->markAsCanceled($this);
    }

    /**
     * @return $this
     *
     * @throws LogicException
     */
    public function resume()
    {
        app(UpdateSubscriptionLifecycle::class)->resume($this);

        return $this;
    }

    public function currentPeriodStart(DateTimeZone | string | int | null $timezone = null): ?CarbonInterface
    {
        if (! $this->next_billing_at) {
            return null;
        }

        $interval = $this->billing_interval ?? 'month';
        $intervalCount = $this->billing_interval_count > 0 ? $this->billing_interval_count : 1;
        $cycle = new BillingCycle($interval, $intervalCount);
        $start = $this->next_billing_at->copy()->sub($cycle->interval, $cycle->count);

        return $timezone ? $start->setTimezone($timezone) : $start;
    }

    public function currentPeriodEnd(DateTimeZone | string | int | null $timezone = null): ?CarbonInterface
    {
        if (! $this->next_billing_at) {
            return null;
        }

        return $timezone ? $this->next_billing_at->copy()->setTimezone($timezone) : $this->next_billing_at->copy();
    }

    /**
     * Charge the subscription using the default payment method (recurring token).
     */
    public function charge(?int $amount = null): Payment
    {
        /** @var BillableModel|null $customer */
        $customer = $this->customer;

        if (! $customer instanceof BillableModel) {
            throw InvalidCustomer::missingBillable($this);
        }

        if ($amount === null && $this->hasUnknownPrices()) {
            throw new InvalidArgumentException('Cannot charge a subscription with unknown item prices. Provide unit_amount for every item.');
        }

        $amount = $amount ?? $this->renewalAmount();
        Cashier::assertAmountWithinBounds($amount);

        $recurringTokenId = $this->recurringToken();

        if ($recurringTokenId === null || $recurringTokenId === '') {
            throw new InvalidArgumentException('A recurring payment token is required to charge a subscription.');
        }

        return $customer->chargeWithRecurringToken(
            $amount,
            $recurringTokenId,
            [
                'reference' => "Subscription {$this->type} - Period {$this->next_billing_at?->format('Y-m-d')}",
                'idempotency_key' => "subscription-{$this->id}-{$this->next_billing_at?->format('Y-m-d')}",
            ]
        );
    }

    /**
     * Get the recurring token (payment method) for this subscription.
     */
    public function recurringToken(): ?string
    {
        /** @var BillableModel|null $customer */
        $customer = $this->customer;

        return $this->recurring_token ?? $customer?->defaultPaymentMethod()?->id();
    }

    /**
     * @return $this
     */
    public function setRecurringToken(string $token)
    {
        app(UpdateSubscriptionLifecycle::class)->setRecurringToken($this, $token);

        return $this;
    }

    public function hasIncompletePayment(): bool
    {
        return $this->pastDue() || $this->incomplete();
    }

    public function hasDiscount(): bool
    {
        return ! is_null($this->coupon_id);
    }

    public function discount(): ?Discount
    {
        if (! $this->hasDiscount()) {
            return null;
        }

        $billable = $this->billableModel();

        if (! $billable instanceof BillableModel) {
            return null;
        }

        return new Discount([
            'coupon' => $this->coupon_id,
            'amount' => $this->coupon_discount,
            'start' => $this->coupon_applied_at,
            'end' => $this->calculateDiscountEnd(),
            'currency' => $billable->preferredCurrency(),
        ]);
    }

    /**
     * @return Collection<int, Discount>
     */
    public function discounts(): Collection
    {
        $discount = $this->discount();

        if (! $discount) {
            return collect();
        }

        return collect([$discount]);
    }

    /**
     * @throws InvalidCoupon
     */
    public function applyCoupon(string $couponId): void
    {
        app(UpdateSubscriptionDiscount::class)->applyCoupon($this, $couponId);
    }

    public function applyPromotionCode(string $promotionCodeId): void
    {
        $this->applyCoupon($promotionCodeId);
    }

    public function removeDiscount(): void
    {
        app(UpdateSubscriptionDiscount::class)->removeDiscount($this);
    }

    public function latestPayment(): ?Payment
    {
        $billable = $this->billableModel();
        $attempt = $this->renewalAttempts()
            ->whereNotNull('purchase_id')
            ->orderByDesc('completed_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $attempt instanceof RenewalAttempt) {
            return null;
        }

        $purchase = $this->purchaseForAttempt($attempt);

        if (! $purchase instanceof PurchaseData) {
            return null;
        }

        $payment = new Payment($purchase);

        if ($billable instanceof Model && $billable instanceof BillableModel) {
            $payment->setCustomer($billable);
        }

        return $payment;
    }

    /**
     * Sync the CHIP status of the subscription.
     *
     * Since CHIP doesn't have native subscriptions, this method
     * recalculates the status based on local state.
     */
    public function syncChipStatus(): void
    {
        app(UpdateSubscriptionLifecycle::class)->syncChipStatus($this);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return $this
     *
     * @throws SubscriptionUpdateFailure
     */
    public function addPrice(string $price, ?int $quantity = 1, array $options = []): static
    {
        app(UpdateSubscriptionItems::class)->addPrice($this, $price, $quantity, $options);

        return $this;
    }

    /**
     * @return $this
     *
     * @throws SubscriptionUpdateFailure
     */
    public function removePrice(string $price): static
    {
        app(UpdateSubscriptionItems::class)->removePrice($this, $price);

        return $this;
    }

    public function upcomingInvoice(): ?Invoice
    {
        if ($this->canceled()) {
            return null;
        }

        $nextBilling = $this->next_billing_at;

        if ($nextBilling === null) {
            return null;
        }

        $billable = $this->billableModel();

        if (! $billable instanceof Model || ! $billable instanceof BillableModel) {
            return null;
        }

        $this->loadMissing('items');

        if ($this->items->isEmpty()) {
            return null;
        }

        $currency = $billable->preferredCurrency();
        $total = $this->renewalAmount();

        $purchase = PurchaseData::from([
            'id' => "upcoming-{$this->id}",
            'type' => 'purchase',
            'client' => [
                'email' => $billable->chipEmail(),
                'full_name' => $billable->chipName(),
            ],
            'purchase' => [
                'currency' => $currency,
                'products' => $this->items->map(fn (SubscriptionItem $item): array => [
                    'name' => $item->chip_product ?? $item->chip_price ?? 'Subscription item',
                    'price' => $item->unit_amount ?? 0,
                    'quantity' => $item->quantity ?? 1,
                    'discount' => 0,
                ])->all(),
                'total' => max(0, $total),
            ],
            'brand_id' => config('chip.collect.brand_id', ''),
            'status' => 'created',
            'reference' => "Subscription {$this->type}",
            'due' => $nextBilling->timestamp,
        ]);

        return new Invoice($billable, $purchase);
    }

    public function latestInvoice(): ?Invoice
    {
        return $this->invoices(1)->first();
    }

    /**
     * Get a collection of the subscription's invoices.
     *
     * Each invoice resolves one live CHIP purchase, so results are bounded;
     * pass null to explicitly opt out of the limit.
     *
     * @return Collection<int, Invoice>
     */
    public function invoices(?int $limit = 25): Collection
    {
        $billable = $this->billableModel();

        if (! $billable instanceof Model || ! $billable instanceof BillableModel) {
            return collect();
        }

        $seenPurchaseIds = [];

        $query = $this->renewalAttempts()
            ->whereNotNull('purchase_id')
            ->orderByDesc('completed_at')
            ->orderByDesc('created_at');

        if ($limit !== null) {
            $query->limit(max(1, $limit));
        }

        return $query->get()
            ->map(function (RenewalAttempt $attempt) use ($billable, &$seenPurchaseIds): ?Invoice {
                $purchase = $this->purchaseForAttempt($attempt);

                if (! $purchase instanceof PurchaseData || isset($seenPurchaseIds[$purchase->id])) {
                    return null;
                }

                $seenPurchaseIds[$purchase->id] = true;

                return new Invoice($billable, $purchase);
            })
            ->filter(fn (?Invoice $invoice): bool => $invoice instanceof Invoice)
            ->values();
    }

    public function paused(): bool
    {
        return $this->chip_status === SubscriptionStatus::Paused;
    }

    public function scopeWherePaused(Builder $query): void
    {
        $query->where('chip_status', SubscriptionStatus::Paused);
    }

    /**
     * @return $this
     */
    public function pause(): static
    {
        app(UpdateSubscriptionLifecycle::class)->pause($this);

        return $this;
    }

    /**
     * @return $this
     */
    public function unpause(): static
    {
        app(UpdateSubscriptionLifecycle::class)->unpause($this);

        return $this;
    }

    /**
     * @throws SubscriptionUpdateFailure
     */
    public function guardAgainstIncomplete(): void
    {
        if ($this->incomplete()) {
            throw SubscriptionUpdateFailure::incompleteSubscription((string) $this->getKey(), $this->type);
        }
    }

    /**
     * Make sure a price argument is provided when the subscription is a subscription with multiple prices.
     *
     * @throws InvalidArgumentException
     */
    public function guardAgainstMultiplePrices(): void
    {
        if ($this->hasMultiplePrices()) {
            throw new InvalidArgumentException(
                'This method requires a price argument since the subscription has multiple prices.'
            );
        }
    }

    /**
     * Calculate the total subscription amount based on items.
     *
     * Unknown item prices (null unit_amount) count as zero here so display
     * and reporting paths stay total-tolerant. Money movement must never
     * rely on this coercion: check hasUnknownPrices() first and fail
     * closed when any price is unknown.
     */
    public function calculateSubscriptionAmount(): int
    {
        $this->loadMissing('items');

        $total = 0;

        foreach ($this->items as $item) {
            $amount = $item->totalAmount();

            if ($amount > PHP_INT_MAX - $total) {
                throw new InvalidArgumentException('Subscription total exceeds the supported range.');
            }

            $total += $amount;
        }

        return $total;
    }

    public function hasUnknownPrices(): bool
    {
        $this->loadMissing('items');

        return $this->items->contains(
            fn (SubscriptionItem $item): bool => $item->unit_amount === null
        );
    }

    /**
     * Calculate the amount due for the next renewal (items minus any
     * coupon discount that is still within its duration window).
     */
    public function renewalAmount(): int
    {
        return max(0, $this->calculateSubscriptionAmount() - $this->applicableCouponDiscount());
    }

    /**
     * Resolve the stored coupon discount honoring its duration window.
     */
    public function applicableCouponDiscount(): int
    {
        $discount = (int) ($this->coupon_discount ?? 0);

        if ($discount <= 0 || ! is_string($this->coupon_id) || $this->coupon_id === '') {
            return 0;
        }

        $duration = $this->coupon_duration;

        if ($duration === null || $duration === 'forever') {
            return $discount;
        }

        if ($duration === 'once') {
            if (! $this->coupon_applied_at instanceof CarbonInterface) {
                return $discount;
            }

            $consumed = $this->renewalAttempts()
                ->where('created_at', '>', $this->coupon_applied_at)
                ->whereIn('status', ['claimed', 'unknown', 'completed'])
                ->exists();

            return $consumed ? 0 : $discount;
        }

        if ($duration === 'repeating') {
            try {
                $end = $this->calculateDiscountEnd();
            } catch (Throwable) {
                return $discount;
            }

            if ($end === null) {
                return $discount;
            }

            return CarbonImmutable::now()->lessThan($end) ? $discount : 0;
        }

        return $discount;
    }

    protected static function booted(): void
    {
        static::creating(function (self $subscription): void {
            if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
                return;
            }

            if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->autoAssignOnCreate) {
                return;
            }

            $owner = $subscription->resolveOwner();

            if ($owner === null) {
                return;
            }

            $billableType = $subscription->getAttribute('billable_type');
            $billableId = $subscription->getAttribute('billable_id');

            if (
                (bool) config('cashier-chip.owner.validate_billable_owner', true)
                && is_string($billableType)
                && $billableType !== ''
                && $billableId !== null
            ) {
                $billableModel = Relation::getMorphedModel($billableType)
                    ?? $billableType;

                if (! is_a($billableModel, Model::class, true)) {
                    throw new AuthorizationException('Cross-tenant subscription write blocked.');
                }

                $exists = is_a($owner, $billableModel)
                    && (string) $owner->getKey() === (string) $billableId
                    ? true
                    : app(CustomerOwnerResolver::class)
                        ->scopeQuery($billableModel::query()->whereKey($billableId), $owner)
                        ->exists();

                if (! $exists) {
                    throw new AuthorizationException('Cross-tenant subscription write blocked.');
                }
            }

            if (! $subscription->hasOwner()) {
                $subscription->assignOwner($owner);
            }
        });

        static::creating(function (self $subscription): void {
            if ($subscription->trial_ends_at !== null && $subscription->trial_started_at === null) {
                $subscription->trial_started_at = CarbonImmutable::now();
            }
        });

        static::saving(function (self $subscription): void {
            new BillingCycle(
                $subscription->billing_interval ?? 'month',
                (int) ($subscription->billing_interval_count ?? 1),
            );
        });

        static::deleting(function (Subscription $subscription): void {
            app(UpdateSubscriptionItems::class)->deleteAll($subscription);
        });
    }

    protected function resolveOwner(): ?Model
    {
        return OwnerContext::resolve();
    }

    private function billableModel(): ?Model
    {
        $this->loadMissing('billable');
        $billable = $this->getRelation('billable');

        if (! $billable instanceof Model || ! $billable instanceof BillableModel) {
            return null;
        }

        return $billable;
    }

    /**
     * Memoized CHIP purchases for this model instance only.
     *
     * @var array<string, PurchaseData|null>
     */
    private array $purchaseCache = [];

    private function purchaseForAttempt(RenewalAttempt $attempt): ?PurchaseData
    {
        if (! is_string($attempt->purchase_id) || $attempt->purchase_id === '') {
            return null;
        }

        if (! array_key_exists($attempt->purchase_id, $this->purchaseCache)) {
            try {
                $this->purchaseCache[$attempt->purchase_id] = Cashier::chip()->getPurchase($attempt->purchase_id);
            } catch (Throwable) {
                $this->purchaseCache[$attempt->purchase_id] = null;
            }
        }

        return $this->purchaseCache[$attempt->purchase_id];
    }

    /**
     * @return Factory
     */
    protected static function newFactory()
    {
        return SubscriptionFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chip_status' => SubscriptionStatus::class,
            'recurring_token' => 'encrypted',
            'ends_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
            'past_due_at' => 'immutable_datetime',
            'trial_started_at' => 'immutable_datetime',
            'renewed_at' => 'immutable_datetime',
            'quantity' => 'integer',
            'trial_ends_at' => 'immutable_datetime',
            'next_billing_at' => 'immutable_datetime',
            'coupon_discount' => 'integer',
            'coupon_applied_at' => 'immutable_datetime',
        ];
    }

    protected function retrieveCoupon(string $couponId): ?Coupon
    {
        return app(UpdateSubscriptionDiscount::class)->retrieveCoupon($couponId);
    }

    /**
     * Calculate when the discount ends based on duration.
     */
    protected function calculateDiscountEnd(): ?CarbonInterface
    {
        if (! $this->coupon_applied_at || ! $this->coupon_duration) {
            return null;
        }

        return match ($this->coupon_duration) {
            'once' => $this->next_billing_at,
            'forever' => null,
            'repeating' => $this->coupon_applied_at->copy()->addMonths(
                ($this->coupon_id === null ? null : $this->retrieveCoupon($this->coupon_id)?->durationInMonths()) ?? 1
            ),
            default => null,
        };
    }
}
