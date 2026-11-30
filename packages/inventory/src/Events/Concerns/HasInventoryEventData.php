<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Events\Concerns;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Trait providing common event data functionality for inventory events.
 *
 * Implements InventoryEventInterface methods for event sourcing and analytics.
 * Use in inventory event classes that need event store integration.
 */
trait HasInventoryEventData
{
    protected string $eventId;

    protected DateTimeImmutable $occurredAt;

    protected bool $persist = true;

    abstract public function getEventType(): string;

    abstract protected function resolveQuantity(): int;

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getInventoryableType(): string
    {
        return $this->inventoryable->getMorphClass();
    }

    public function getInventoryableId(): string | int
    {
        return $this->inventoryable->getKey();
    }

    public function getQuantity(): int
    {
        return $this->resolveQuantity();
    }

    public function getLocationId(): ?string
    {
        return null;
    }

    public function getCartId(): ?string
    {
        return $this->cartId;
    }

    public function shouldPersist(): bool
    {
        return $this->persist;
    }

    public function withPersistence(bool $persist): static
    {
        $clone = clone $this;
        $clone->persist = $persist;

        return $clone;
    }

    /**
     * Create an event without persistence (for replays, testing).
     */
    public function withoutPersistence(): static
    {
        return $this->withPersistence(false);
    }

    /**
     * @return array<string, mixed>
     */
    public function toEventPayload(): array
    {
        return [
            'event_type' => $this->getEventType(),
            'event_id' => $this->eventId,
            'occurred_at' => $this->occurredAt->format('c'),
            'inventoryable_type' => $this->getInventoryableType(),
            'inventoryable_id' => $this->getInventoryableId(),
            'quantity' => $this->getQuantity(),
            'location_id' => $this->getLocationId(),
            'cart_id' => $this->getCartId(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getEventMetadata(): array
    {
        return [
            'source' => 'inventory',
            'version' => '1.0',
            'timestamp' => $this->occurredAt->format('c'),
        ];
    }

    /**
     * Initialize event data. Call in constructor.
     */
    protected function initializeEventData(): void
    {
        $this->eventId = (string) Str::uuid();
        $this->occurredAt = new DateTimeImmutable;
    }
}
