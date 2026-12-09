<?php

declare(strict_types=1);

namespace AIArmada\Cart\Storage;

final readonly class CartStorageSnapshot
{
    /**
     * @param  array<string, mixed>  $items
     * @param  array<string, mixed>  $conditions
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $id,
        public int $version,
        public array $items = [],
        public array $conditions = [],
        public array $metadata = [],
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {}

    public function revision(): CartRevision
    {
        return CartRevision::of($this->id, $this->version);
    }
}
