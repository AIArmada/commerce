<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource\Pages;

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class EditTrackedProperty extends EditRecord
{
    protected static string $resource = TrackedPropertyResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(PropertyAdministration::class)->update((string) $record->getKey(), $data);
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            $field = str_contains(mb_strtolower($message), 'timezone')
                ? 'timezone'
                : (str_contains(mb_strtolower($message), 'currency') ? 'currency' : 'name');

            throw ValidationException::withMessages(['data.' . $field => $message]);
        }

        return $record->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
