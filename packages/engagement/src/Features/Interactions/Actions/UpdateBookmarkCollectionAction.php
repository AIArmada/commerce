<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class UpdateBookmarkCollectionAction
{
    /** @param array<string, mixed> $data */
    public function execute(BookmarkCollection $collection, array $data): BookmarkCollection
    {
        return $collection->getConnection()->transaction(function () use ($collection, $data): BookmarkCollection {
            $collection = BookmarkCollection::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(BookmarkCollection::class, $collection->id, lockForUpdate: true)
                : BookmarkCollection::query()->whereKey($collection->id)->lockForUpdate()->firstOrFail();

            if (! $collection->fill(Arr::only($data, ['name', 'description', 'visibility', 'status', 'sort_order']))->save()) {
                throw new RuntimeException('Bookmark collection update was cancelled.');
            }

            return $collection;
        });
    }
}
