<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\BookmarkCollectionResource\Pages;

use AIArmada\Engagement\Features\Interactions\Api\InteractionsApi;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\BookmarkCollectionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateBookmarkCollection extends CreateRecord
{
    protected static string $resource = BookmarkCollectionResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $collection = app(InteractionsApi::class)->createBookmarkCollection($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($collection->id);
    }
}
