<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Api;

interface LocationVisibility
{
    /** @return array{owner_type: string|null, owner_id: int|string|null}|null */
    public function visibleOwner(string $locationId): ?array;

    /** @return array{owner_type: string|null, owner_id: int|string|null}|null */
    public function writableOwner(string $locationId): ?array;

    /** @return array{owner_type: string|null, owner_id: int|string|null}|null */
    public function scopedOwner(string $locationId): ?array;

    public function isVisible(string $locationId): bool;

    public function isWritable(string $locationId): bool;

    public function lockWritable(string $locationId, bool $activeOnly = false): bool;

    /** @return iterable<array{id: string, name: string}> */
    public function activeLocations(bool $exactOwner = false): iterable;
}
