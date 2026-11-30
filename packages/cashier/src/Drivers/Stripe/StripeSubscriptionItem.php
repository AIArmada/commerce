<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\SubscriptionItemContract;
use Carbon\CarbonInterface;
use Laravel\Cashier\SubscriptionItem;

/**
 * Wrapper for Stripe subscription item.
 */
class StripeSubscriptionItem implements SubscriptionItemContract
{
    public function __construct(
        protected SubscriptionItem $item
    ) {}

    public function id(): string
    {
        return (string) $this->item->getKey();
    }

    public function gatewayId(): string
    {
        return (string) $this->item->getAttribute('stripe_id');
    }

    public function gateway(): string
    {
        return 'stripe';
    }

    public function priceId(): string
    {
        return (string) $this->item->getAttribute('stripe_price');
    }

    public function productId(): ?string
    {
        $product = $this->item->getAttribute('stripe_product');

        return is_string($product) && $product !== '' ? $product : null;
    }

    public function quantity(): ?int
    {
        $quantity = $this->item->getAttribute('quantity');

        return is_int($quantity) ? $quantity : null;
    }

    public function currentPeriodStart(): ?CarbonInterface
    {
        return $this->item->currentPeriodStart();
    }

    public function currentPeriodEnd(): ?CarbonInterface
    {
        return $this->item->currentPeriodEnd();
    }

    public function updateQuantity(int $quantity): static
    {
        $this->item->updateQuantity($quantity);

        return $this;
    }

    public function incrementQuantity(int $count = 1): static
    {
        $this->item->incrementQuantity($count);

        return $this;
    }

    public function decrementQuantity(int $count = 1): static
    {
        $this->item->decrementQuantity($count);

        return $this;
    }

    /**
     * Swap to a new price.
     *
     * @param  array<string, mixed>  $options
     */
    public function swap(string $price, array $options = []): static
    {
        $this->item->swap($price, $options);

        return $this;
    }

    public function asGatewayItem(): SubscriptionItem
    {
        return $this->item;
    }

    /**
     * Convert to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'gateway_id' => $this->gatewayId(),
            'gateway' => $this->gateway(),
            'price_id' => $this->priceId(),
            'product_id' => $this->productId(),
            'quantity' => $this->quantity(),
        ];
    }
}
