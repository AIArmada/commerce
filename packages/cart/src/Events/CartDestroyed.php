<?php

declare(strict_types=1);

namespace AIArmada\Cart\Events;

use AIArmada\Cart\Events\Concerns\HasCartEventData;
use AIArmada\CommerceSupport\Contracts\Events\CartEventInterface;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class CartDestroyed implements CartEventInterface
{
    use Dispatchable;
    use HasCartEventData;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * Create a new cart destroyed event instance.
     *
     * @param  string  $identifier  The cart identifier that was destroyed
     * @param  string  $instance  The cart instance name that was destroyed
     * @param  string|null  $cartId  The cart UUID (captured before destruction)
     * @param  string|null  $owner_type  The owner morph class for the destroyed cart scope
     * @param  string|int|null  $owner_id  The owner key for the destroyed cart scope
     */
    public function __construct(
        public readonly string $identifier,
        public readonly string $instance,
        public readonly ?string $cartId = null,
        public readonly ?string $owner_type = null,
        public readonly string | int | null $owner_id = null,
    ) {
        $this->initializeEventData();
    }

    public function getEventType(): string
    {
        return 'cart.destroyed';
    }

    public function getCartIdentifier(): string
    {
        return $this->identifier;
    }

    public function getCartInstance(): string
    {
        return $this->instance;
    }

    public function getCartId(): ?string
    {
        return $this->cartId;
    }

    public function getOwnerType(): ?string
    {
        return $this->owner_type;
    }

    public function getOwnerId(): string | int | null
    {
        return $this->owner_id;
    }

    /**
     * Get the event data as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'identifier' => $this->identifier,
            'instance_name' => $this->instance,
            'cart_id' => $this->cartId,
            'owner_type' => $this->owner_type,
            'owner_id' => $this->owner_id !== null ? (string) $this->owner_id : null,
            'timestamp' => CarbonImmutable::now()->toISOString(),
        ];
    }
}
