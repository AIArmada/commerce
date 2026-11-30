<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Events;

use AIArmada\CommerceSupport\Contracts\Events\InventoryEventInterface;
use AIArmada\Inventory\Events\Concerns\HasInventoryEventData;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class InventoryAllocated implements InventoryEventInterface, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use HasInventoryEventData;
    use SerializesModels;

    /**
     * @param  Collection<int, InventoryAllocation>  $allocations
     */
    public function __construct(
        public Model $inventoryable,
        public Collection $allocations,
        public string $cartId
    ) {
        $this->initializeEventData();
    }

    public function getEventType(): string
    {
        return 'inventory.allocated';
    }

    public function getTotalQuantity(): int
    {
        return $this->allocations->sum('quantity');
    }

    protected function resolveQuantity(): int
    {
        return $this->getTotalQuantity();
    }

    public function getLocationCount(): int
    {
        return $this->allocations->unique('location_id')->count();
    }
}
