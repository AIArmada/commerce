<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources\InventoryBatchResource\Pages;

use AIArmada\FilamentInventory\Resources\InventoryBatchResource;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateInventoryBatch extends CreateRecord
{
    protected static string $resource = InventoryBatchResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $batch = app(TraceabilityApi::class)->registerBatch((string) $data['inventory_level_id'], $data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($batch->id);
    }
}
