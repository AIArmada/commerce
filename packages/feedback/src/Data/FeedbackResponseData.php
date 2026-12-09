<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Data;

use JsonSerializable;

final readonly class FeedbackResponseData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $feedback_form_id,
        public string $status,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'feedback_form_id' => $this->feedback_form_id,
            'status' => $this->status,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
