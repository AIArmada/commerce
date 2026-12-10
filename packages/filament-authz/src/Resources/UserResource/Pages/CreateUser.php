<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Resources\UserResource\Pages;

use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\FilamentAuthz\Resources\UserResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        unset($data['roles'], $data['permissions']);

        return $data;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $reference = app(AuthorizationApi::class)->createUser(static::getModel(), $data);

        $user = EloquentRecordReference::resolve($reference);

        if ($user === null) {
            throw new LogicException('A persisted user is required.');
        }

        return $user;
    }
}
