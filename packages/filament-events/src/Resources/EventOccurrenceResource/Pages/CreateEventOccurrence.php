<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventOccurrenceResource\Pages;

use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\FilamentEvents\Resources\EventOccurrenceResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class CreateEventOccurrence extends CreateRecord
{
    protected static string $resource = EventOccurrenceResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $event = EventWriteGuard::findOrFail((string) $data['event_id']);

        Gate::forUser(Filament::auth()->user())->authorize('create', EventOccurrenceResource::getModel());
        Gate::forUser(Filament::auth()->user())->authorize('update', $event);

        $occurrenceId = app(CatalogApi::class)->createEventOccurrence((string) $event->getKey(), $data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($occurrenceId);
    }
}
