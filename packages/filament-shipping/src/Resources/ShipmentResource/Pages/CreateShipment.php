<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ShipmentResource\Pages;

use AIArmada\FilamentShipping\Resources\ShipmentResource;
use AIArmada\Shipping\Features\Shipments\Api\ManageManualShipment;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateShipment extends CreateRecord
{
    protected static string $resource = ShipmentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail(app(ManageManualShipment::class)->create($data));
    }
}
