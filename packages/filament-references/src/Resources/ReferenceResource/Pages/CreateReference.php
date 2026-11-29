<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources\ReferenceResource\Pages;

use AIArmada\FilamentReferences\Resources\ReferenceResource;
use AIArmada\FilamentReferences\Support\FormValidation;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

final class CreateReference extends CreateRecord
{
    protected static string $resource = ReferenceResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return parent::handleRecordCreation($data);
        } catch (ValidationException $exception) {
            throw FormValidation::forData($exception);
        }
    }
}
