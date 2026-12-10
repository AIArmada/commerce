<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocEmailTemplateResource\Pages;

use AIArmada\Docs\Features\Delivery\Api\DeliveryApi;
use AIArmada\FilamentDocs\Resources\DocEmailTemplateResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditDocEmailTemplate extends EditRecord
{
    protected static string $resource = DocEmailTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->using(function (Model $record): bool {
                    app(DeliveryApi::class)->deleteEmailTemplates([(string) $record->getKey()]);

                    return true;
                }),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();
        abort_unless($record instanceof $modelClass, 404);
        app(DeliveryApi::class)->updateEmailTemplate((string) $record->getKey(), $data);

        return $record->refresh();
    }
}
