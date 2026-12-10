<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Api;

interface ReservationsApi
{
    /** @return class-string */
    public function inventoryAllocationModelClass(): string;

    public function releaseAllocation(string $allocationId): int;

    public function cleanupExpiredAllocations(): int;
}
