<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Events\Concerns;

use AIArmada\Vouchers\Data\VoucherType;
use DateTimeImmutable;
use Illuminate\Support\Str;

trait HasVoucherEventData
{
    protected string $eventId;

    protected DateTimeImmutable $occurredAt;

    protected bool $persist = true;

    abstract public function getEventType(): string;

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getVoucherCode(): string
    {
        return $this->voucher->code;
    }

    public function getVoucherId(): ?string
    {
        return $this->voucher->id;
    }

    public function getCartIdentifier(): ?string
    {
        if (! property_exists($this, 'cart') || $this->cart === null) {
            return null;
        }

        return $this->cart->getIdentifier();
    }

    public function getCartInstance(): ?string
    {
        if (! property_exists($this, 'cart') || $this->cart === null) {
            return null;
        }

        return $this->cart->getInstanceName();
    }

    public function getDiscountAmountCents(): ?int
    {
        if ($this->voucher->type !== VoucherType::Fixed) {
            return null;
        }

        return $this->voucher->value;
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

    public function withoutPersistence(): static
    {
        return $this->withPersistence(false);
    }

    /**
     * Convert event to a storable payload.
     *
     * @return array<string, mixed>
     */
    public function toEventPayload(): array
    {
        return [
            'event_type' => $this->getEventType(),
            'event_id' => $this->eventId,
            'occurred_at' => $this->occurredAt->format('c'),
            'voucher_code' => $this->getVoucherCode(),
            'voucher_id' => $this->getVoucherId(),
            'cart_identifier' => $this->getCartIdentifier(),
            'cart_instance' => $this->getCartInstance(),
            'discount_cents' => $this->getDiscountAmountCents(),
        ];
    }

    /**
     * Get event metadata for storage.
     *
     * @return array<string, mixed>
     */
    public function getEventMetadata(): array
    {
        return [
            'source' => 'vouchers',
            'version' => '1.0',
            'timestamp' => $this->occurredAt->format('c'),
        ];
    }

    protected function initializeEventData(): void
    {
        $this->eventId = (string) Str::uuid();
        $this->occurredAt = new DateTimeImmutable;
    }
}
