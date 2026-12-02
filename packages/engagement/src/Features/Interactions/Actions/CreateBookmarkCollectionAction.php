<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class CreateBookmarkCollectionAction
{
    /** @param array<string, mixed> $data */
    public function execute(array $data): BookmarkCollection
    {
        return (new BookmarkCollection)->getConnection()->transaction(function () use ($data): BookmarkCollection {
            $collection = BookmarkCollection::query()->make(Arr::only($data, ['name', 'description', 'visibility', 'status', 'sort_order']));

            if (! $collection->save()) {
                throw new RuntimeException('Bookmark collection creation was cancelled.');
            }

            return $collection;
        });
    }
}
