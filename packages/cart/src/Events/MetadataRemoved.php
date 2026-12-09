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

final class MetadataRemoved implements CartEventInterface
{
    use Dispatchable;
    use HasCartEventData;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * Create a new metadata removed event
     *
     * @param  string  $key  The metadata key that was removed
     * @param  Cart  $cart  The cart instance
     */
    public function __construct(
        public readonly string $key,
        public readonly Cart $cart,
    ) {
        $this->initializeEventData();
    }

    public function getEventType(): string
    {
        return 'cart.metadata.removed';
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
            'key' => $this->key,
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
