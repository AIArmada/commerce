<?php

declare(strict_types=1);

namespace AIArmada\Cart\Events;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Events\Concerns\HasCartEventData;
use AIArmada\CommerceSupport\Contracts\Events\CartEventInterface;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Event dispatched when a condition is added to the cart level
 *
 * This event is fired whenever a new condition (discount, tax, fee, etc.)
 * is added to the entire cart. Useful for tracking promotional usage, analytics,
 * and triggering related business logic.
 *
 * @since 2.0.0
 */
final class CartConditionAdded implements CartEventInterface
{
    use Dispatchable;
    use HasCartEventData;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * Create a new cart condition added event
     *
     * @param  CartCondition  $condition  The condition that was added to the cart
     * @param  Cart  $cart  The cart instance the condition was added to
     * @param  int|null  $baseValueMinor  The pre-mutation base amount in minor units
     */
    public function __construct(
        public readonly CartCondition $condition,
        public readonly Cart $cart,
        public readonly ?int $baseValueMinor = null,
    ) {
        $this->initializeEventData();
    }

    public function getEventType(): string
    {
        return 'cart.condition.added';
    }

    public function getCartIdentifier(): string
    {
        return $this->cart->getIdentifier();
    }

    public function getCartInstance(): string
    {
        return $this->cart->instance();
    }

    /**
     * Get the cart ID (UUID) if available.
     */
    public function getCartId(): ?string
    {
        return $this->cart->getId();
    }

    /**
     * Get the condition's calculated impact on the cart
     *
     * @return float The monetary impact of the condition (positive for charges, negative for discounts)
     */
    public function getConditionImpact(): float
    {
        $baseValue = $this->baseValueMinor ?? $this->cart->getRawSubtotal();

        return $this->condition->getCalculatedValue($baseValue);
    }

    /**
     * Get event data for broadcasting or logging
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'condition' => [
                'name' => $this->condition->getName(),
                'type' => $this->condition->getType(),
                'value' => $this->condition->getValue(),
                'target_definition' => $this->condition->getTargetDefinition()->toArray(),
            ],
            'cart' => [
                'instance' => $this->cart->instance(),
                'items_count' => $this->cart->countItems(),
                'total_quantity' => $this->cart->getTotalQuantity(),
                'subtotal' => $this->cart->getRawSubtotal(),
                'total' => $this->cart->getRawTotal(),
            ],
            'impact' => $this->getConditionImpact(),
            'timestamp' => CarbonImmutable::now()->toISOString(),
        ];
    }
}
