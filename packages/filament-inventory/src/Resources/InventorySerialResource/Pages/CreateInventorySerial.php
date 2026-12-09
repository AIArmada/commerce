<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages;

use AIArmada\FilamentInventory\Resources\InventorySerialResource;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateInventorySerial extends CreateRecord
{
    protected static string $resource = InventorySerialResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $serial = app(TraceabilityApi::class)->registerSerial((string) $data['inventory_level_id'], $data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($serial->id);
    }
}
