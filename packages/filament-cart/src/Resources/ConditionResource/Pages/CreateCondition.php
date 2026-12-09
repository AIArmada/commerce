<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Resources\ConditionResource\Pages;

use AIArmada\Cart\Features\Conditions\Api\ConditionsApi;
use AIArmada\FilamentCart\Resources\ConditionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateCondition extends CreateRecord
{
    protected static string $resource = ConditionResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['rules'] = app(ConditionsApi::class)->normalizeRulesDefinition(
            is_array($data['rules'] ?? null) ? $data['rules'] : null,
            ! empty($data['rules']['factory_keys'] ?? [])
        );

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        $condition = app(ConditionsApi::class)->createCondition($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($condition->id);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
