<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Chip;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\SubscriptionBuilderContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\PaymentOperationLimiter;
use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\SubscriptionBuilder;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Wrapper for CHIP subscription builder.
 *
 * This class wraps the CashierChip SubscriptionBuilder and adapts it
 * to the unified SubscriptionBuilderContract interface.
 */
class ChipSubscriptionBuilder implements SubscriptionBuilderContract
{
    protected SubscriptionBuilder $builder;

    /**
     * Create a new CHIP subscription builder.
     *
     * @param  string|array<string>  $prices
     */
    public function __construct(
        protected BillableContract $billable,
        protected string $type,
        string | array $prices = []
    ) {
        if (! $billable instanceof Model || ! $billable instanceof BillableModel) {
            throw new InvalidArgumentException('CHIP subscriptions require a billable Eloquent model using the cashier-chip Billable implementation.');
        }

        // Directly instantiate the native SubscriptionBuilder to avoid
        // conflicts with the unified cashier package's method overrides
        /** @var BillableContract&Model&BillableModel $billable */
        $this->builder = new SubscriptionBuilder($billable, $type, $prices);
    }

    public function gateway(): string
    {
        return 'chip';
    }

    /** @param string|array<array-key, mixed> $price */
    public function price(string | array $price, ?int $quantity = 1): self
    {
        $this->builder->price($price, $quantity);

        return $this;
    }

    public function quantity(?int $quantity, ?string $price = null): self
    {
        $this->builder->quantity($quantity, $price);

        return $this;
    }

    public function trialDays(int $trialDays): self
    {
        $this->builder->trialDays($trialDays);

        return $this;
    }

    public function trialUntil(CarbonInterface $trialUntil): self
    {
        $this->builder->trialUntil($trialUntil);

        return $this;
    }

    public function skipTrial(): self
    {
        $this->builder->skipTrial();

        return $this;
    }

    public function billingInterval(string $interval, int $count = 1): self
    {
        $this->builder->billingInterval($interval, $count);

        return $this;
    }

    public function monthly(int $count = 1): self
    {
        $this->builder->monthly($count);

        return $this;
    }

    public function yearly(int $count = 1): self
    {
        $this->builder->yearly($count);

        return $this;
    }

    public function weekly(int $count = 1): self
    {
        $this->builder->weekly($count);

        return $this;
    }

    public function daily(int $count = 1): self
    {
        $this->builder->daily($count);

        return $this;
    }

    public function anchorBillingCycleOn(DateTimeInterface | CarbonInterface $date): self
    {
        $this->builder->anchorBillingCycleOn($date);

        return $this;
    }

    /**
     * Apply a coupon.
     *
     * Uses the vouchers package integration in cashier-chip.
     */
    public function withCoupon(?string $coupon): self
    {
        if ($coupon) {
            $this->builder->withCoupon($coupon);
        }

        return $this;
    }

    /**
     * Apply a promotion code.
     *
     * Uses the vouchers package integration in cashier-chip.
     */
    public function withPromotionCode(?string $promotionCode): self
    {
        if ($promotionCode) {
            $this->builder->withPromotionCode($promotionCode);
        }

        return $this;
    }

    /**
     * Set metadata on the subscription.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function withMetadata(array $metadata): self
    {
        $this->builder->withMetadata($metadata);

        return $this;
    }

    public function allowPaymentFailures(): self
    {
        $this->builder->allowPaymentFailures();

        return $this;
    }

    /**
     * Add a new subscription without immediate payment.
     *
     * @param  array<string, mixed>  $options
     */
    public function add(array $options = []): SubscriptionContract
    {
        $subscription = $this->runCreation(
            'create_subscription',
            fn (): mixed => $this->builder->add($options),
        );

        return new ChipSubscription($subscription);
    }

    /**
     * Create the subscription with payment.
     *
     * @param  array<string, mixed>  $options
     */
    public function create(?string $paymentMethod = null, array $options = []): SubscriptionContract
    {
        $subscription = $this->runCreation(
            'create_subscription',
            fn (): mixed => $this->builder->create($paymentMethod, $options),
        );

        return new ChipSubscription($subscription);
    }

    private function runCreation(string $operation, Closure $callback): mixed
    {
        return PaymentOperationLimiter::run(
            $this->gateway(),
            $operation,
            $this->billable,
            function () use ($callback): mixed {
                ActionGuard::assertBillableInScope($this->billable);

                return $callback();
            },
        );
    }

    /**
     * Create a checkout session for the subscription.
     *
     * @param  array<string, mixed>  $sessionOptions
     */
    public function checkout(array $sessionOptions = []): CheckoutContract
    {
        ActionGuard::assertBillableInScope($this->billable);

        $checkout = $this->builder->checkout($sessionOptions);

        return new ChipCheckout($checkout->asChipPurchase());
    }

    public function getType(): string
    {
        return $this->builder->getType();
    }

    /**
     * Get the items/prices on the builder.
     *
     * @return array<string, mixed>
     */
    public function getItems(): array
    {
        return $this->builder->getItems();
    }

    public function getTrialEnd(): ?CarbonInterface
    {
        return $this->builder->getTrialEnd();
    }

    /**
     * Get the metadata.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->builder->getMetadata();
    }

    public function asGatewayBuilder(): SubscriptionBuilder
    {
        return $this->builder;
    }
}
