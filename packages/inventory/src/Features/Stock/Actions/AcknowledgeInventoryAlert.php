<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Persistence\AlertDispatchService;
use Illuminate\Support\Facades\DB;

final readonly class AcknowledgeInventoryAlert
{
    public function __construct(private AlertDispatchService $alerts) {}

    public function handle(InventoryLevel $level, ?string $note = null): void
    {
        DB::transaction(function () use ($level, $note): void {
            $this->alerts->acknowledgeAlertInTransaction($level, $note);
        });
    }
}
