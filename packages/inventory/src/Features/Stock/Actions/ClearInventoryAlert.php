<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Persistence\AlertDispatchService;
use Illuminate\Support\Facades\DB;

final readonly class ClearInventoryAlert
{
    public function __construct(private AlertDispatchService $alerts) {}

    public function handle(InventoryLevel $level): void
    {
        DB::transaction(function () use ($level): void {
            $this->alerts->clearAlertInTransaction($level);
        });
    }
}
