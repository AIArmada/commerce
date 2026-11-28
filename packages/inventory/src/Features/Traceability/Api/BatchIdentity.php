<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Api;

interface BatchIdentity
{
    /** @return array{inventoryable_type: string, inventoryable_id: string, location_id: string, owner_type: string|null, owner_id: int|string|null}|null */
    public function writableIdentity(string $batchId): ?array;

    public function matchesWritableBatch(string $batchId, string $type, string $id, ?string $locationId): bool;
}
