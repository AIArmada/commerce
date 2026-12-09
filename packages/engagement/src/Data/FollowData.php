<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Data;

use JsonSerializable;

final readonly class FollowData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $follower_type,
        public string $follower_id,
        public string $followable_type,
        public string $followable_id,
        public string $status,
        public ?string $notification_level,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'follower_type' => $this->follower_type,
            'follower_id' => $this->follower_id,
            'followable_type' => $this->followable_type,
            'followable_id' => $this->followable_id,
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
