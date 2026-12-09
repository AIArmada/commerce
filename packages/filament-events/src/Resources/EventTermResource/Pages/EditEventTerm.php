<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventTermResource\Pages;

use AIArmada\Events\Features\Taxonomy\Api\TaxonomyApi;
use AIArmada\FilamentEvents\Resources\EventTermResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditEventTerm extends EditRecord
{
    protected static string $resource = EventTermResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        app(TaxonomyApi::class)->saveEventTerm((string) $record->getAttribute('event_taxonomy_id'), (string) $record->getKey(), $data, Filament::auth()->user());

        return $record->refresh();
    }
}
