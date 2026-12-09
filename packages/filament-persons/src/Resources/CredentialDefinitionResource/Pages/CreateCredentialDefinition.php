<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources\CredentialDefinitionResource\Pages;

use AIArmada\FilamentPersons\Resources\CredentialDefinitionResource;
use AIArmada\Persons\Features\Credentials\Api\CredentialsApi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateCredentialDefinition extends CreateRecord
{
    protected static string $resource = CredentialDefinitionResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $definition = app(CredentialsApi::class)->createCredentialDefinition($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($definition->id);
    }
}
