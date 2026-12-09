<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Data;

use JsonSerializable;

final readonly class ReminderData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $recipient_type,
        public string $recipient_id,
        public string $remindable_type,
        public string $remindable_id,
        public string $reminder_type,
        public string $status,
        public ?string $channel,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'recipient_type' => $this->recipient_type,
            'recipient_id' => $this->recipient_id,
            'remindable_type' => $this->remindable_type,
            'remindable_id' => $this->remindable_id,
            'reminder_type' => $this->reminder_type,
            'status' => $this->status,
            'channel' => $this->channel,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
