<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Data;

use JsonSerializable;

final readonly class BookmarkCollectionData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $slug,
        public ?string $description,
        public string $visibility,
        public string $status,
        public int $sort_order,
        public bool $is_default,
        public bool $is_system,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'visibility' => $this->visibility,
            'status' => $this->status,
            'sort_order' => $this->sort_order,
            'is_default' => $this->is_default,
            'is_system' => $this->is_system,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
