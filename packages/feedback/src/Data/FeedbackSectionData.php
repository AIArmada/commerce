<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Data;

use JsonSerializable;

final readonly class FeedbackSectionData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $feedback_form_id,
        public ?string $key,
        public string $title,
        public int $order_column,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'feedback_form_id' => $this->feedback_form_id,
            'key' => $this->key,
            'title' => $this->title,
            'order_column' => $this->order_column,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
