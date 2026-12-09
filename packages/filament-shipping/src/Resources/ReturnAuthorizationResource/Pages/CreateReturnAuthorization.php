<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource\Pages;

use AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource;
use AIArmada\Shipping\Features\Returns\Api\ManageReturnAuthorization;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReturnAuthorization extends CreateRecord
{
    protected static string $resource = ReturnAuthorizationResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail(app(ManageReturnAuthorization::class)->create($data));
    }
}
