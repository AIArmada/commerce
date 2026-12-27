<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Billing;

use AIArmada\CashierChip\Concerns\AllowsCoupons;
use AIArmada\CashierChip\Concerns\HandlesPaymentFailures;
use AIArmada\CashierChip\Concerns\InteractsWithPaymentBehavior;
use AIArmada\CashierChip\Concerns\Prorates;
use AIArmada\CashierChip\Data\BillingCycle;
use AIArmada\CashierChip\Features\Subscriptions\Actions\ProvisionCheckoutSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Api\CreateSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionDraft;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Traits\Conditionable;
use InvalidArgumentException;
use Throwable;

class SubscriptionBuilder
{
    use AllowsCoupons;
    use Conditionable;
    use HandlesPaymentFailures;
    use InteractsWithPaymentBehavior;
    use Prorates;

    /** @var Model&BillableModel */
    protected Model $owner;

    protected string $type;

    /** @var array<array-key, array<string, mixed>> */
    protected array $items = [];

    protected ?CarbonInterface $trialExpires = null;

    protected bool $skipTrial = false;

    /**
     * The billing interval (day, week, month, year).
     */
    protected string $billingInterval = 'month';

    protected int $billingIntervalCount = 1;

    protected ?CarbonInterface $billingCycleAnchor = null;

    /** @var array<string, mixed> */
    protected array $metadata = [];

    /**
     * @param  string|array<array-key, string|array<string, mixed>>  $prices
     *
     * @phpstan-param Model&BillableModel $owner
     */
    public function __construct(Model $owner, string $type, string | array $prices = [])
    {
        $this->type = $type;
        $this->owner = $owner;

        foreach ((array) $prices as $price) {
            $this->price($price);
        }
    }

    /**
     * @param  string|array<string, mixed>  $price
     * @return $this
     */
    public function price(string | array $price, ?int $quantity = 1)
    {
        $options = is_array($price) ? $price : ['price' => $price];

        $resolvedQuantity = $options['quantity'] ?? $quantity;

        if ($resolvedQuantity !== null) {
            $options['quantity'] = max(1, (int) $resolvedQuantity);
        }

        if (isset($options['unit_amount'])) {
            $unitAmount = (int) $options['unit_amount'];

            if ($unitAmount < 0) {
                throw new InvalidArgumentException('Subscription item unit amount must be a non-negative integer.');
            }

            $options['unit_amount'] = $unitAmount;
        }

        if (! isset($options['price']) || ! is_string($options['price']) || $options['price'] === '') {
            throw new InvalidArgumentException('A non-empty price identifier is required.');
        }

        $this->items[$options['price']] = $options;

        return $this;
    }

    /**
     * Specify the quantity of a subscription item.
     *
     * @return $this
     */
    public function quantity(?int $quantity, ?string $price = null)
    {
        if (is_null($price)) {
            if (empty($this->items)) {
                throw new InvalidArgumentException('No price specified for quantity update.');
            }

            if (count($this->items) > 1) {
                throw new InvalidArgumentException('Price is required when creating subscriptions with multiple prices.');
            }

            $price = Arr::first($this->items)['price'] ?? throw new InvalidArgumentException('No price specified for quantity update.');
        }

        $item = $this->items[$price] ?? ['price' => $price];
        $item['quantity'] = $quantity;

        return $this->price($item, $quantity);
    }

    /**
     * Specify the number of days of the trial.
     *
     * @return $this
     */
    public function trialDays(int $trialDays)
    {
        $this->trialExpires = CarbonImmutable::now()->addDays($trialDays);

        return $this;
    }

    /**
     * Specify the ending date of the trial.
     *
     * @return $this
     */
    public function trialUntil(CarbonInterface $trialUntil)
    {
        $this->trialExpires = $trialUntil;

        return $this;
    }

    /**
     * Force the trial to end immediately.
     *
     * @return $this
     */
    public function skipTrial()
    {
        $this->skipTrial = true;

        return $this;
    }

    /**
     * Set the billing interval.
     *
     * @param  string  $interval  (day, week, month, year)
     * @return $this
     */
    public function billingInterval(string $interval, int $count = 1)
    {
        new BillingCycle($interval, $count);

        $this->billingInterval = $interval;
        $this->billingIntervalCount = $count;

        return $this;
    }

    /**
     * Set monthly billing.
     *
     * @return $this
     */
    public function monthly(int $count = 1)
    {
        return $this->billingInterval('month', $count);
    }

    /**
     * Set yearly billing.
     *
     * @return $this
     */
    public function yearly(int $count = 1)
    {
        return $this->billingInterval('year', $count);
    }

    /**
     * Set weekly billing.
     *
     * @return $this
     */
    public function weekly(int $count = 1)
    {
        return $this->billingInterval('week', $count);
    }

    /**
     * Set daily billing.
     *
     * @return $this
     */
    public function daily(int $count = 1)
    {
        return $this->billingInterval('day', $count);
    }

    /**
     * Change the billing cycle anchor on a subscription creation.
     *
     * @return $this
     */
    public function anchorBillingCycleOn(DateTimeInterface | CarbonInterface $date)
    {
        $this->billingCycleAnchor = CarbonImmutable::instance($date);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return $this
     */
    public function withMetadata(array $metadata)
    {
        $this->metadata = (array) $metadata;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function add(array $options = []): Model & SubscriptionRecord
    {
        return $this->create(null, $options);
    }

    /**
     * Create a new subscription.
     *
     * Since CHIP doesn't have native subscriptions, we:
     * 1. Ensure the customer exists in CHIP
     * 2. Create local subscription record
     * 3. Optionally charge immediately or wait for first billing date
     *
     * @param  string|null  $recurringToken  The CHIP recurring token for payments
     * @param  array<string, mixed>  $options
     *
     * @throws Exception
     */
    public function create(?string $recurringToken = null, array $options = []): Model & SubscriptionRecord
    {
        if ($this->items === []) {
            throw new InvalidArgumentException('At least one price is required when starting subscriptions.');
        }

        $billable = EloquentRecordReference::fromModel($this->owner);

        if ($billable === null) {
            throw new InvalidArgumentException('A persisted CHIP billable is required to create subscriptions.');
        }

        $draft = new SubscriptionDraft(
            billable: $billable,
            type: $this->type,
            items: $this->items,
            cycle: new BillingCycle($this->billingInterval, $this->billingIntervalCount),
            trialEndsAt: $this->skipTrial || $this->trialExpires === null
                ? null
                : CarbonImmutable::instance($this->trialExpires),
            billingCycleAnchor: $this->billingCycleAnchor === null
                ? null
                : CarbonImmutable::instance($this->billingCycleAnchor),
            couponId: $this->couponId ?? $this->promotionCodeId,
            recurringToken: $recurringToken,
        );

        $reference = app(CreateSubscription::class)->create($draft);
        $model = Cashier::$subscriptionModel;
        $subscription = (new $model)->newQuery()
            ->where('billable_type', $billable->type)
            ->where('billable_id', $billable->id)
            ->whereKey($reference->id)
            ->firstOrFail();

        if (! $subscription instanceof SubscriptionRecord || $subscription->getMorphClass() !== $reference->type) {
            throw new InvalidArgumentException('The configured subscription model does not implement the subscription record contract.');
        }

        $subscription->setRelation('billable', $this->owner);

        return $subscription;
    }

    /**
     * Create a new subscription and charge immediately.
     *
     * @param  int  $amount  Amount in cents
     * @param  array<string, mixed>  $options
     */
    public function createAndCharge(?string $recurringToken = null, int $amount = 0, array $options = []): Model & SubscriptionRecord
    {
        $subscription = $this->create($recurringToken, $options);

        if (! $subscription->onTrial() && $amount > 0) {
            $subscription->charge($amount);
        }

        return $subscription;
    }

    /**
     * @param  array<string, mixed>  $sessionOptions
     * @return Checkout
     */
    public function checkout(array $sessionOptions = [])
    {
        if (empty($this->items)) {
            throw new Exception('At least one price is required when starting subscriptions.');
        }

        if ($this->hasUnknownPrices()) {
            throw new InvalidArgumentException('Cannot checkout a subscription with unknown item prices. Provide unit_amount for every item.');
        }

        $amount = $this->calculateTotalAmount();

        $couponId = $this->couponId ?? $this->promotionCodeId;
        $couponDiscount = 0;
        $couponDuration = null;

        if ($couponId !== null && $couponId !== '') {
            $this->validateCouponForCheckout($couponId);
            $coupon = $this->retrieveCoupon($couponId);

            if ($coupon !== null) {
                $couponDiscount = $coupon->calculateDiscount($amount);
                $couponDuration = $coupon->duration();
            }
        }

        if (isset($sessionOptions['products'])) {
            throw new InvalidArgumentException('Subscription checkout products must be defined by subscription prices.');
        }

        $sessionMetadata = is_array($sessionOptions['metadata'] ?? null) ? $sessionOptions['metadata'] : [];
        unset($sessionOptions['metadata'], $sessionOptions['recurring'], $sessionOptions['products']);

        $trialEndsAt = ! $this->skipTrial && $this->trialExpires !== null
            ? CarbonImmutable::instance($this->trialExpires)
            : null;

        $cycle = new BillingCycle($this->billingInterval, $this->billingIntervalCount);
        $subscription = app(ProvisionCheckoutSubscription::class)->handle(
            billable: $this->owner,
            type: $this->type,
            items: $this->items,
            cycle: $cycle,
            trialEndsAt: $trialEndsAt,
            couponId: $couponId,
            couponDiscount: $couponDiscount,
            couponDuration: $couponDuration,
        );

        $metadata = array_merge($this->metadata, $sessionMetadata, [
            'subscription_type' => $this->type,
            'subscription_id' => (string) $subscription->getKey(),
            'billing_interval' => $this->billingInterval,
            'billing_interval_count' => $this->billingIntervalCount,
            'items' => json_encode($this->items),
        ]);

        unset($metadata['trial_ends_at'], $metadata['coupon_id'], $metadata['coupon_discount']);

        if ($trialEndsAt !== null) {
            $metadata['trial_ends_at'] = $trialEndsAt->toIso8601String();
        }

        if ($couponId) {
            $metadata['coupon_id'] = $couponId;
        }

        $checkout = Checkout::customer($this->owner)
            ->recurring()
            ->withMetadata($metadata);

        if ($this->couponId) {
            $checkout->withCoupon($this->couponId);
        }

        if ($this->promotionCodeId) {
            $checkout->withPromotionCode($this->promotionCodeId);
        }

        if ($this->allowPromotionCodes) {
            $checkout->allowPromotionCodes();
        }

        try {
            $created = $checkout->create(
                $amount,
                array_merge([
                    'reference' => "Subscription: {$this->type}",
                ], $sessionOptions)
            );

            $subscription->forceFill(['chip_id' => $created->id()])->save();

            return $created;
        } catch (Throwable $exception) {
            $subscription->delete();

            throw $exception;
        }
    }

    /** @return array<array-key, array<string, mixed>> */
    public function getItems(): array
    {
        return $this->items;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTrialEnd(): ?CarbonInterface
    {
        return $this->trialExpires;
    }

    public function getSkipTrial(): bool
    {
        return $this->skipTrial;
    }

    public function getBillingInterval(): string
    {
        return $this->billingInterval;
    }

    public function getBillingIntervalCount(): int
    {
        return $this->billingIntervalCount;
    }

    public function getBillingCycleAnchor(): ?CarbonInterface
    {
        return $this->billingCycleAnchor;
    }

    /** @return array<string, mixed> */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * Get the owner (billable) model.
     *
     * @return Model&BillableModel
     */
    public function getOwner(): Model
    {
        return $this->owner;
    }

    public function getCouponId(): ?string
    {
        return $this->couponId;
    }

    public function getPromotionCodeId(): ?string
    {
        return $this->promotionCodeId;
    }

    public function getTotalAmount(): int
    {
        return $this->calculateTotalAmount();
    }

    public function hasUnknownPrices(): bool
    {
        return collect($this->items)->contains(
            fn ($item): bool => ($item['unit_amount'] ?? null) === null
        );
    }

    public function getNextBillingDate(): CarbonInterface
    {
        return $this->calculateNextBillingDate();
    }

    public function retrieveCoupon(string $couponId): ?Coupon
    {
        $service = VoucherIntegration::service();
        $voucherData = $service->find($couponId);

        if (! $voucherData) {
            return null;
        }

        return new Coupon($voucherData);
    }

    protected function calculateNextBillingDate(): CarbonInterface
    {
        if ($this->billingCycleAnchor) {
            return $this->billingCycleAnchor->copy();
        }

        return (new BillingCycle($this->billingInterval, $this->billingIntervalCount))->advance(CarbonImmutable::now());
    }

    protected function calculateTotalAmount(): int
    {
        $total = 0;

        foreach ($this->items as $item) {
            $amount = $item['unit_amount'] ?? 0;
            $quantity = $item['quantity'] ?? 1;

            if ($amount > intdiv(PHP_INT_MAX - $total, $quantity)) {
                throw new InvalidArgumentException('Subscription total exceeds the supported range.');
            }

            $total += $amount * $quantity;
        }

        return $total;
    }
}
