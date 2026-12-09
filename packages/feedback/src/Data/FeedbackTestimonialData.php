<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Data;

use JsonSerializable;

final readonly class FeedbackTestimonialData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $status,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
