<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Resources\UserResource\Pages;

use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\FilamentAuthz\Resources\UserResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['roles'], $data['permissions']);

        return $data;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $reference = EloquentRecordReference::fromModel($record);

        if ($reference === null) {
            throw new InvalidArgumentException('A persisted user is required.');
        }

        app(AuthorizationApi::class)->updateUser($reference, $data);

        return $record->refresh();
    }
}
