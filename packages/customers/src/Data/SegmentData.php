<?php

declare(strict_types=1);

namespace AIArmada\Customers\Data;

use JsonSerializable;

final readonly class SegmentData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $type,
        public ?string $description,
        public bool $is_automatic,
        public int $priority,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'type' => $this->type,
            'description' => $this->description,
            'is_automatic' => $this->is_automatic,
            'priority' => $this->priority,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
