<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

/**
 * Contract for checkout builders.
 */
interface CheckoutBuilderContract
{
    public function customer(BillableContract $customer): static;

    public function price(string $price, int $quantity = 1): static;

    /**
     * Add multiple prices/products to the checkout.
     *
     * @param  array<string, int>  $prices  Price ID => Quantity
     */
    public function prices(array $prices): static;

    public function successUrl(string $url): static;

    public function cancelUrl(string $url): static;

    /**
     * Set the mode (payment, subscription, setup).
     */
    public function mode(string $mode): static;

    /**
     * Apply a coupon or promotion code.
     */
    public function coupon(string $coupon): static;

    public function allowPromotionCodes(bool $allow = true): static;

    public function collectTaxIds(bool $collect = true): static;

    /**
     * Set metadata for the checkout.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function metadata(array $metadata): static;

    public function trialDays(int $days): static;

    public function create(): CheckoutContract;
}
