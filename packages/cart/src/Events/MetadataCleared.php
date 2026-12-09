<?php

declare(strict_types=1);

namespace AIArmada\Cart\Events;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Events\Concerns\HasCartEventData;
use AIArmada\CommerceSupport\Contracts\Events\CartEventInterface;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class MetadataCleared implements CartEventInterface
{
    use Dispatchable;
    use HasCartEventData;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * Create a new metadata cleared event
     *
     * @param  Cart  $cart  The cart instance
     */
    public function __construct(
        public readonly Cart $cart,
    ) {
        $this->initializeEventData();
    }

    public function getEventType(): string
    {
        return 'cart.metadata.cleared';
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
     * Get event data for broadcasting or logging
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cart' => [
                'identifier' => $this->cart->getIdentifier(),
                'instance' => $this->cart->instance(),
                'items_count' => $this->cart->countItems(),
                'total' => $this->cart->getRawTotal(),
            ],
            'timestamp' => CarbonImmutable::now()->toIso8601String(),
        ];
    }
}
