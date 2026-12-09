<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Resources\TitleResource\Pages;

use AIArmada\FilamentPersons\Resources\TitleResource;
use AIArmada\Persons\Features\Titles\Api\TitlesApi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateTitle extends CreateRecord
{
    protected static string $resource = TitleResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $title = app(TitlesApi::class)->createTitle($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($title->id);
    }
}
