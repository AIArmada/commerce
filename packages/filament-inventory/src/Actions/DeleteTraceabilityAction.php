<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\Inventory\Features\Traceability\Actions\DeleteTraceabilityRecord;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use Filament\Actions\DeleteAction;

final readonly class DeleteTraceabilityAction
{
    public static function make(?string $name = null): DeleteAction
    {
        return DeleteAction::make($name)
            ->using(static fn (InventoryBatch | InventorySerial $record, DeleteTraceabilityRecord $deleteRecord): bool => $deleteRecord->execute($record));
    }
}
