<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Chip;

use AIArmada\Cashier\Contracts\SubscriptionItemContract;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use Carbon\CarbonInterface;

/**
 * Wrapper for CHIP subscription item.
 */
class ChipSubscriptionItem implements SubscriptionItemContract
{
    public function __construct(
        protected SubscriptionItem $item
    ) {}

    public function id(): string
    {
        return (string) $this->item->id;
    }

    public function gatewayId(): string
    {
        return $this->item->chip_id ?? (string) $this->item->id;
    }

    public function gateway(): string
    {
        return 'chip';
    }

    public function priceId(): string
    {
        return $this->item->chip_price ?? '';
    }

    public function productId(): ?string
    {
        return $this->item->chip_product;
    }

    public function quantity(): ?int
    {
        return $this->item->quantity;
    }

    public function currentPeriodStart(): ?CarbonInterface
    {
        return $this->item->subscription?->currentPeriodStart();
    }

    public function currentPeriodEnd(): ?CarbonInterface
    {
        return $this->item->subscription?->currentPeriodEnd();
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
