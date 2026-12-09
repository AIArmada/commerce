<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods\EntryPoints\Filament\Resources\ContactMethodResource\Pages;

use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\FilamentContacting\Features\ContactMethods\EntryPoints\Filament\Resources\ContactMethodResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditContactMethod extends EditRecord
{
    protected static string $resource = ContactMethodResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['country_code'] = isset($data['country_code'])
            ? mb_strtoupper((string) $data['country_code'])
            : null;

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();
        abort_unless($record instanceof $modelClass, 404);

        app(ContactMethodsApi::class)->updateContactMethod((string) $record->getKey(), $data);

        return $record->refresh();
    }
}
