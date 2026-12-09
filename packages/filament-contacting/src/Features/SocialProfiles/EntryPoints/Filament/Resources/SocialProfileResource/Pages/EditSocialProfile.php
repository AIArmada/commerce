<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Resources\SocialProfileResource\Pages;

use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Resources\SocialProfileResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditSocialProfile extends EditRecord
{
    protected static string $resource = SocialProfileResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();
        abort_unless($record instanceof $modelClass, 404);

        app(SocialProfilesApi::class)->updateSocialProfile((string) $record->getKey(), $data);

        return $record->refresh();
    }
}
