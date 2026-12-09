<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Data;

use JsonSerializable;

final readonly class SubscriptionData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $subscriber_type,
        public string $subscriber_id,
        public ?string $subscribable_type,
        public ?string $subscribable_id,
        public string $subscription_type,
        public string $status,
        public ?string $notification_level,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'subscriber_type' => $this->subscriber_type,
            'subscriber_id' => $this->subscriber_id,
            'subscribable_type' => $this->subscribable_type,
            'subscribable_id' => $this->subscribable_id,
            'subscription_type' => $this->subscription_type,
            'status' => $this->status,
            'notification_level' => $this->notification_level,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
