<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources\InventoryLocationResource\Pages;

use AIArmada\FilamentInventory\Resources\InventoryLocationResource;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateInventoryLocation extends CreateRecord
{
    protected static string $resource = InventoryLocationResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $location = app(StockApi::class)->createLocation($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($location->id);
    }
}
