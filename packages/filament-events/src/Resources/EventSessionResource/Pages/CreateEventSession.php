<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventSessionResource\Pages;

use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\Resources\EventSessionResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class CreateEventSession extends CreateRecord
{
    protected static string $resource = EventSessionResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $occurrence = ModelResolver::occurrenceClass()::query()
            ->findOrFail((string) $data['event_occurrence_id']);

        $event = EventWriteGuard::findOrFail((string) $occurrence->getAttribute('event_id'));
        Gate::forUser(Filament::auth()->user())->authorize('create', EventSessionResource::getModel());
        Gate::forUser(Filament::auth()->user())->authorize('update', $event);
        Gate::forUser(Filament::auth()->user())->authorize('update', $occurrence);

        $sessionId = app(CatalogApi::class)->createEventSession((string) $occurrence->getKey(), $data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($sessionId);
    }
}
