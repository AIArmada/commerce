<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\VenueSpaceResource\Pages;

use AIArmada\Events\Features\Venues\Api\VenuesApi;
use AIArmada\FilamentEvents\Resources\VenueSpaceResource;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditVenueSpace extends EditRecord
{
    protected static string $resource = VenueSpaceResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        app(VenuesApi::class)->saveVenueSpace((string) $record->getKey(), $data, Filament::auth()->user());

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->using(fn (Model $record): bool => app(VenuesApi::class)->deleteVenueSpace((string) $record->getKey(), Filament::auth()->user())),
        ];
    }
}
