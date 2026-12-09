<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Data;

use JsonSerializable;

final readonly class BookmarkData implements JsonSerializable
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public string $id,
        public string $bookmarker_type,
        public string $bookmarker_id,
        public string $bookmarkable_type,
        public string $bookmarkable_id,
        public string $status,
        public ?string $notes,
        public ?string $source,
        public ?array $metadata,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'bookmarker_type' => $this->bookmarker_type,
            'bookmarker_id' => $this->bookmarker_id,
            'bookmarkable_type' => $this->bookmarkable_type,
            'bookmarkable_id' => $this->bookmarkable_id,
            'status' => $this->status,
            'notes' => $this->notes,
            'source' => $this->source,
            'metadata' => $this->metadata,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
