<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources\CredentialDefinitionResource\Pages;

use AIArmada\FilamentPersons\Resources\CredentialDefinitionResource;
use AIArmada\Persons\Features\Credentials\Api\CredentialsApi;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class EditCredentialDefinition extends EditRecord
{
    protected static string $resource = CredentialDefinitionResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        if (! $record instanceof $modelClass) {
            throw new InvalidArgumentException('Invalid CredentialDefinition record.');
        }

        app(CredentialsApi::class)->updateCredentialDefinition((string) $record->getKey(), $data);

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make()
                ->using(fn (Model $record): bool => app(CredentialsApi::class)->deleteCredentialDefinition((string) $record->getKey())),
        ];
    }
}
