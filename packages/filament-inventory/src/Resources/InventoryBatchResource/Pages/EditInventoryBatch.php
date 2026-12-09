<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources\InventoryBatchResource\Pages;

use AIArmada\FilamentInventory\Actions\DeleteTraceabilityAction;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditInventoryBatch extends EditRecord
{
    protected static string $resource = InventoryBatchResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        abort_unless($record instanceof $modelClass, 404);

        app(TraceabilityApi::class)->updateBatch((string) $record->getKey(), $data);

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteTraceabilityAction::make(),
        ];
    }
}
