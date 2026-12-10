<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use Carbon\CarbonImmutable;
use JsonSerializable;

final readonly class WebhookCallRecord implements JsonSerializable
{
    /**
     * @param  array<string, mixed>|null  $headers
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, mixed>|null  $attachments
     * @param  array<string, mixed>|null  $exception
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $url,
        public ?array $headers,
        public ?array $payload,
        public ?array $attachments,
        public ?array $exception,
        public ?string $status,
        public ?string $eventType,
        public ?string $eventId,
        public int $retryCount,
        public ?CarbonImmutable $lastRetryAt,
        public ?CarbonImmutable $processedAt,
        public ?CarbonImmutable $failedAt,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $updatedAt,
        public ?string $ownerType,
        public ?string $ownerId,
        public array $attributes,
    ) {}

    public function extension(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $attributes = $this->attributes;

        unset($attributes['signature'], $attributes['public_key']);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'status' => $this->status,
            'event_type' => $this->eventType,
            'event_id' => $this->eventId,
            'retry_count' => $this->retryCount,
            'last_retry_at' => $this->lastRetryAt,
            'processed_at' => $this->processedAt,
            'failed_at' => $this->failedAt,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'owner_type' => $this->ownerType,
            'owner_id' => $this->ownerId,
            'attributes' => $attributes,
        ];
    }
}
