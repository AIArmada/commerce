<?php

declare(strict_types=1);

namespace AIArmada\Cart\Data;

final readonly class SnapshotExportData
{
    /**
     * @param  array<string, mixed>|null  $items
     * @param  array<string, mixed>|null  $conditions
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public string $id,
        public string $identifier,
        public string $instance,
        public ?string $ownerType,
        public string | int | null $ownerId,
        public ?array $items,
        public ?array $conditions,
        public ?array $metadata,
    ) {}
}
