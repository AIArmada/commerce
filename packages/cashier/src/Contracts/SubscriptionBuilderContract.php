<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

use Carbon\CarbonInterface;
use DateTimeInterface;

/**
 * Contract for subscription builders.
 */
interface SubscriptionBuilderContract
{
    public function gateway(): string;

    /** @param string|array<array-key, mixed> $price */
    public function price(string | array $price, ?int $quantity = 1): self;

    public function quantity(?int $quantity, ?string $price = null): self;

    public function trialDays(int $trialDays): self;

    public function trialUntil(CarbonInterface $trialUntil): self;

    public function skipTrial(): self;

    public function billingInterval(string $interval, int $count = 1): self;

    public function monthly(int $count = 1): self;

    public function yearly(int $count = 1): self;

    public function weekly(int $count = 1): self;

    public function daily(int $count = 1): self;

    public function anchorBillingCycleOn(DateTimeInterface | CarbonInterface $date): self;

    /**
     * Set the coupon/promotion code.
     */
    public function withCoupon(?string $coupon): self;

    public function withPromotionCode(?string $promotionCode): self;

    /**
     * Set metadata on the subscription.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function withMetadata(array $metadata): self;

    /**
     * Allow incomplete payments.
     */
    public function allowPaymentFailures(): self;

    /**
     * Add the subscription to the database without payment.
     *
     * @param  array<string, mixed>  $options
     */
    public function add(array $options = []): SubscriptionContract;

    /**
     * Create the subscription with payment.
     *
     * @param  array<string, mixed>  $options
     */
    public function create(?string $paymentMethod = null, array $options = []): SubscriptionContract;

    /**
     * Create a checkout session for the subscription.
     *
     * @param  array<string, mixed>  $sessionOptions
     */
    public function checkout(array $sessionOptions = []): CheckoutContract;

    public function getType(): string;

    /**
     * Get the items/prices on the builder.
     *
     * @return array<string, mixed>
     */
    public function getItems(): array;

    public function getTrialEnd(): ?CarbonInterface;

    /**
     * Get the metadata.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array;
}
