<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\BookmarkCollectionResource\Pages;

use AIArmada\Engagement\Features\Interactions\Api\InteractionsApi;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\BookmarkCollectionResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditBookmarkCollection extends EditRecord
{
    protected static string $resource = BookmarkCollectionResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        if (! $record instanceof $modelClass) {
            abort(404);
        }

        app(InteractionsApi::class)->updateBookmarkCollection((string) $record->getKey(), $data);

        return $record->refresh();
    }
}
