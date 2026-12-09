<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ShippingZoneResource\Pages;

use AIArmada\FilamentShipping\Resources\ShippingZoneResource;
use AIArmada\Shipping\Features\Rates\Api\ManageRateConfiguration;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateShippingZone extends CreateRecord
{
    protected static string $resource = ShippingZoneResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $id = app(ManageRateConfiguration::class)->createZone($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($id);
    }
}
