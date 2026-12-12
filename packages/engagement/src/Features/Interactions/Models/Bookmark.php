<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Engagement\Database\Factories\BookmarkFactory;
use AIArmada\Engagement\Enums\BookmarkStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $bookmarker_type
 * @property string $bookmarker_id
 * @property string $bookmarkable_type
 * @property string $bookmarkable_id
 * @property BookmarkStatus $status
 * @property string|null $notes
 * @property CarbonImmutable|null $bookmarked_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $archived_at
 * @property string|null $source
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Collection<int, BookmarkCollectionItem> $collectionItems
 */
final class Bookmark extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'engagement.owner';

    protected $fillable = [
        'bookmarker_type',
        'bookmarker_id',
        'bookmarkable_type',
        'bookmarkable_id',
        'status',
        'notes',
        'bookmarked_at',
        'removed_at',
        'archived_at',
        'source',
        'metadata',
    ];

    public function getTable(): string
    {
        return config('engagement.database.tables.bookmarks', 'bookmarks');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function bookmarker(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function bookmarkable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<BookmarkCollectionItem, $this>
     */
    public function collectionItems(): HasMany
    {
        return $this->hasMany(BookmarkCollectionItem::class);
    }

    /**
     * @param  Builder<Bookmark>  $query
     * @return Builder<Bookmark>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', BookmarkStatus::Active);
    }

    /**
     * @param  Builder<Bookmark>  $query
     * @return Builder<Bookmark>
     */
    public function scopeRemoved(Builder $query): Builder
    {
        return $query->where('status', BookmarkStatus::Removed);
    }

    /**
     * @param  Builder<Bookmark>  $query
     * @return Builder<Bookmark>
     */
    public function scopeArchived(Builder $query): Builder
    {
        return $query->where('status', BookmarkStatus::Archived);
    }

    /**
     * @param  Builder<Bookmark>  $query
     * @return Builder<Bookmark>
     */
    public function scopeForBookmarker(Builder $query, Model $bookmarker): Builder
    {
        return $query->where('bookmarker_type', $bookmarker->getMorphClass())
            ->where('bookmarker_id', $bookmarker->getKey());
    }

    /**
     * @param  Builder<Bookmark>  $query
     * @return Builder<Bookmark>
     */
    public function scopeForBookmarkable(Builder $query, Model $bookmarkable): Builder
    {
        return $query->where('bookmarkable_type', $bookmarkable->getMorphClass())
            ->where('bookmarkable_id', $bookmarkable->getKey());
    }

    public function isActive(): bool
    {
        return $this->status === BookmarkStatus::Active;
    }

    public function isRemoved(): bool
    {
        return $this->status === BookmarkStatus::Removed;
    }

    public function isArchived(): bool
    {
        return $this->status === BookmarkStatus::Archived;
    }

    protected static function newFactory(): BookmarkFactory
    {
        return BookmarkFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BookmarkStatus::class,
            'metadata' => 'array',
            'bookmarked_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }
}
