<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources\PersonResource\Pages;

use AIArmada\FilamentPersons\Resources\PersonResource;
use AIArmada\Persons\Features\Identity\Api\IdentityApi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreatePerson extends CreateRecord
{
    protected static string $resource = PersonResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $person = app(IdentityApi::class)->createPerson($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($person->id);
    }
}
