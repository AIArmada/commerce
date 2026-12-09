<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Api;

interface ReservationsApi
{
    public function inventoryAllocationModelClass(): string;

    public function releaseAllocation(string $allocationId): int;

    public function cleanupExpiredAllocations(): int;
}
