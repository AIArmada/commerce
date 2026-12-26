<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource\Pages;

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreateTrackedProperty extends CreateRecord
{
    protected static string $resource = TrackedPropertyResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $id = app(PropertyAdministration::class)->create($data);
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            $field = str_contains(mb_strtolower($message), 'timezone')
                ? 'timezone'
                : (str_contains(mb_strtolower($message), 'currency') ? 'currency' : 'name');

            throw ValidationException::withMessages(['data.' . $field => $message]);
        }

        return TrackedProperty::query()->findOrFail($id);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! is_string($data['write_key'] ?? null) || $data['write_key'] === '') {
            $data['write_key'] = Str::random(40);
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
