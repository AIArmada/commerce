<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Events;

use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class BatchExpired implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public InventoryBatch $batch,
        public Model $inventoryable
    ) {}

    public function getBatchNumber(): string
    {
        return $this->batch->batch_number;
    }

    public function getRemainingQuantity(): int
    {
        return $this->batch->quantity_on_hand;
    }
}
