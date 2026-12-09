<?php

declare(strict_types=1);

namespace AIArmada\Cart\Events;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Events\Concerns\HasCartEventData;
use AIArmada\Cart\Models\CartItem;
use AIArmada\CommerceSupport\Contracts\Events\CartEventInterface;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class ItemRemoved implements CartEventInterface
{
    use Dispatchable;
    use HasCartEventData;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * Create a new item removed event instance.
     *
     * @param  CartItem  $item  The item that was removed from the cart
     * @param  Cart  $cart  The cart instance where the item was removed from
     */
    public function __construct(
        public readonly CartItem $item,
        public readonly Cart $cart
    ) {
        $this->initializeEventData();
    }

    public function getEventType(): string
    {
        return 'cart.item.removed';
    }

    public function getCartIdentifier(): string
    {
        return $this->cart->getIdentifier();
    }

    public function getCartInstance(): string
    {
        return $this->cart->instance();
    }

    public function getCartId(): ?string
    {
        return $this->cart->getId();
    }

    /**
     * Get the event data as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'item_id' => $this->item->id,
            'item_name' => $this->item->name,
            'quantity' => $this->item->quantity,
            'price' => $this->item->price,
            'identifier' => $this->cart->getIdentifier(),
            'instance_name' => $this->cart->instance(),
            'timestamp' => CarbonImmutable::now()->toISOString(),
        ];
    }
}
