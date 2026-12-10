<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocEmailTemplateResource\Pages;

use AIArmada\Docs\Features\Delivery\Api\DeliveryApi;
use AIArmada\FilamentDocs\Resources\DocEmailTemplateResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateDocEmailTemplate extends CreateRecord
{
    protected static string $resource = DocEmailTemplateResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $id = app(DeliveryApi::class)->createEmailTemplate($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($id);
    }
}
