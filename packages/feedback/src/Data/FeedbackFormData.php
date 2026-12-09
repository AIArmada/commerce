<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Data;

use JsonSerializable;

final readonly class FeedbackFormData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $slug,
        public string $purpose,
        public string $status,
        public string $visibility,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'purpose' => $this->purpose,
            'status' => $this->status,
            'visibility' => $this->visibility,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
