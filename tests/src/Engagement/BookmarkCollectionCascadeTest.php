<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Engagement\Enums\BookmarkCollectionStatus;
use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollectionItem;

beforeEach(function (): void {
    $this->owner = User::query()->create([
        'name' => 'Cascade Owner',
        'email' => 'cascade-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
});

it('deletes bookmark collection items when a collection is deleted', function (): void {
    $bookmark = Bookmark::query()->create([
        'bookmarker_type' => $this->owner->getMorphClass(),
        'bookmarker_id' => $this->owner->getKey(),
        'bookmarkable_type' => $this->owner->getMorphClass(),
        'bookmarkable_id' => $this->owner->getKey(),
        'status' => BookmarkStatus::Active,
    ]);
    $collection = BookmarkCollection::query()->create([
        'name' => 'Cascade Test',
        'visibility' => BookmarkCollection::VISIBILITY_PRIVATE,
        'status' => BookmarkCollectionStatus::Active,
    ]);
    BookmarkCollectionItem::query()->create([
        'bookmark_collection_id' => $collection->id,
        'bookmark_id' => $bookmark->id,
    ]);

    expect(BookmarkCollectionItem::query()->count())->toBe(1);

    $collection->delete();

    expect(BookmarkCollection::query()->count())->toBe(0)
        ->and(BookmarkCollectionItem::query()->count())->toBe(0);
});

it('does not delete other collections items when one collection is deleted', function (): void {
    $bookmark = Bookmark::query()->create([
        'bookmarker_type' => $this->owner->getMorphClass(),
        'bookmarker_id' => $this->owner->getKey(),
        'bookmarkable_type' => $this->owner->getMorphClass(),
        'bookmarkable_id' => $this->owner->getKey(),
        'status' => BookmarkStatus::Active,
    ]);
    $collectionA = BookmarkCollection::query()->create([
        'name' => 'A',
        'visibility' => BookmarkCollection::VISIBILITY_PRIVATE,
        'status' => BookmarkCollectionStatus::Active,
    ]);
    $collectionB = BookmarkCollection::query()->create([
        'name' => 'B',
        'visibility' => BookmarkCollection::VISIBILITY_PRIVATE,
        'status' => BookmarkCollectionStatus::Active,
    ]);
    BookmarkCollectionItem::query()->create([
        'bookmark_collection_id' => $collectionA->id,
        'bookmark_id' => $bookmark->id,
    ]);
    BookmarkCollectionItem::query()->create([
        'bookmark_collection_id' => $collectionB->id,
        'bookmark_id' => $bookmark->id,
    ]);

    $collectionA->delete();

    expect(BookmarkCollectionItem::query()->count())->toBe(1);
});

it('preserves a collection and its items if either deletion is cancelled', function (string $target): void {
    $bookmark = Bookmark::query()->create([
        'bookmarker_type' => $this->owner->getMorphClass(),
        'bookmarker_id' => $this->owner->getKey(),
        'bookmarkable_type' => $this->owner->getMorphClass(),
        'bookmarkable_id' => $this->owner->getKey(),
        'status' => BookmarkStatus::Active,
    ]);
    $collection = BookmarkCollection::query()->create([
        'name' => 'Cancelled Cascade',
        'visibility' => BookmarkCollection::VISIBILITY_PRIVATE,
        'status' => BookmarkCollectionStatus::Active,
    ]);
    $item = BookmarkCollectionItem::query()->create([
        'bookmark_collection_id' => $collection->id,
        'bookmark_id' => $bookmark->id,
    ]);

    if ($target === 'item') {
        BookmarkCollectionItem::deleting(static fn (): bool => false);

        expect(fn () => $collection->delete())->toThrow(RuntimeException::class, 'Bookmark collection item deletion was cancelled.');
    } else {
        BookmarkCollection::deleting(static fn (): bool => false);

        expect($collection->delete())->toBeFalse();
    }

    expect($collection->fresh())->not->toBeNull()
        ->and($item->fresh())->not->toBeNull();
})->with(['item', 'collection']);
