<?php

declare(strict_types=1);

namespace AIArmada\Chip\Events;

use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Enums\WebhookEventType;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Base class for all CHIP purchase-related webhook events.
 *
 * Provides common functionality and accessors for purchase data.
 */
abstract class PurchaseEvent
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    final public function __construct(
        public readonly PurchaseData $purchase,
        public readonly array $payload,
    ) {}

    abstract public function eventType(): WebhookEventType;

    /**
     * Create event from a raw webhook payload.
     *
     * @param  array<string, mixed>  $payload
     */
    final public static function fromPayload(array $payload): static
    {
        $purchase = PurchaseData::from($payload);

        return new static(
            purchase: $purchase,
            payload: $payload,
        );
    }

    final public function getEventTypeValue(): string
    {
        return $this->eventType()->value;
    }

    final public function getReference(): ?string
    {
        return $this->purchase->reference;
    }

    final public function getPurchaseId(): string
    {
        return $this->purchase->id;
    }

    final public function getClientId(): ?string
    {
        return $this->purchase->client_id;
    }

    /**
     * Get the amount in cents.
     */
    final public function getAmount(): int
    {
        return $this->purchase->getAmountInCents();
    }

    final public function getCurrency(): string
    {
        return $this->purchase->getCurrency();
    }

    final public function getStatus(): string
    {
        return $this->purchase->status;
    }

    final public function getCustomerEmail(): ?string
    {
        return $this->purchase->client->email ?? null;
    }

    final public function getCustomerName(): ?string
    {
        return $this->purchase->client->full_name ?? null;
    }

    final public function getRecurringToken(): ?string
    {
        return $this->purchase->recurring_token;
    }

    final public function hasRecurringToken(): bool
    {
        return $this->purchase->recurring_token !== null;
    }

    final public function isTest(): bool
    {
        return $this->purchase->is_test;
    }

    final public function getPaymentMethod(): ?string
    {
        return $this->purchase->transaction_data->payment_method ?? null;
    }

    /**
     * Get purchase metadata.
     *
     * @return array<string, mixed>|null
     */
    final public function getMetadata(): ?array
    {
        return $this->purchase->getMetadata();
    }

    final public function getMetadataValue(string $key, mixed $default = null): mixed
    {
        $metadata = $this->getMetadata();

        return $metadata[$key] ?? $default;
    }
}
