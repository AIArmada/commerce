<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Queries;

use AIArmada\Inventory\Features\Reservations\Api\ReservationsApi;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentReservationsApi implements ReservationsApi
{
    public function __construct(
        private InventoryAllocationService $allocations,
    ) {}

    /** @return class-string<Model> */
    public function inventoryAllocationModelClass(): string
    {
        return InventoryAllocation::class;
    }

    public function releaseAllocation(string $allocationId): int
    {
        $allocation = $this->allocation($allocationId);

        if ($allocation === null) {
            return 0;
        }

        return $this->allocations->releaseAllocation($allocation);
    }

    public function cleanupExpiredAllocations(): int
    {
        return $this->allocations->cleanupExpired();
    }

    private function allocation(string $allocationId): ?InventoryAllocation
    {
        return InventoryAllocation::query()->find($allocationId);
    }
}
