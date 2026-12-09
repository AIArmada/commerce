<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources\InventoryLevelResource\Pages;

use AIArmada\FilamentInventory\Resources\InventoryLevelResource;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class EditInventoryLevel extends EditRecord
{
    protected static string $resource = InventoryLevelResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        abort_unless($record instanceof $modelClass, 404);

        try {
            app(StockApi::class)->updateLevel((string) $record->getKey(), $data);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['data.quantity_on_hand' => $exception->getMessage()]);
        }

        return $record->refresh();
    }
}
