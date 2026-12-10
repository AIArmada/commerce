<?php

declare(strict_types=1);

namespace AIArmada\FilamentSeating\Resources\SeatMapResource\Pages;

use AIArmada\FilamentSeating\Resources\SeatMapResource;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditSeatMap extends EditRecord
{
    protected static string $resource = SeatMapResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(SeatMapResource::canEdit($record), 403);

        app(MapsApi::class)->updateSeatMap((string) $record->getKey(), $data);

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }
}
