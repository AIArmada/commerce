<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\VenueSpaceResource\Pages;

use AIArmada\Events\Features\Venues\Api\VenuesApi;
use AIArmada\FilamentEvents\Resources\VenueSpaceResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateVenueSpace extends CreateRecord
{
    protected static string $resource = VenueSpaceResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $spaceId = app(VenuesApi::class)->saveVenueSpace(null, $data, Filament::auth()->user());
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($spaceId);
    }
}
