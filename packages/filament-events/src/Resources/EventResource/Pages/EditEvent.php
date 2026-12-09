<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventResource\Pages;

use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\FilamentEvents\Resources\EventResource;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditEvent extends EditRecord
{
    protected static string $resource = EventResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        app(CatalogApi::class)->saveEvent((string) $record->getKey(), $data, Filament::auth()->user());

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->using(fn (Model $record): bool => app(CatalogApi::class)->deleteEvent((string) $record->getKey(), Filament::auth()->user())),
        ];
    }
}
