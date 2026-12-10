<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Engagement\Database\Factories\BookmarkCollectionFactory;
use AIArmada\Engagement\Enums\BookmarkCollectionStatus;
use AIArmada\Engagement\Features\Interactions\Actions\DeleteBookmarkCollectionItemsAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $name
 * @property string|null $slug
 * @property string|null $description
 * @property string $visibility
 * @property string $status
 * @property int $sort_order
 * @property bool $is_default
 * @property bool $is_system
 * @property CarbonImmutable|null $archived_at
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Collection<int, BookmarkCollectionItem> $items
 */
final class BookmarkCollection extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'engagement.owner';

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITY_UNLISTED = 'unlisted';

    public const VISIBILITY_PUBLIC = 'public';

    protected $table = 'engagement_bookmark_collections';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'visibility',
        'status',
        'sort_order',
        'is_default',
        'is_system',
        'metadata',
    ];

    public function delete(): ?bool
    {
        $rejected = new RuntimeException('Model deletion was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($rejected): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw $rejected;
                }

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected static function booted(): void
    {
        static::deleting(function (BookmarkCollection $collection): void {
            app(DeleteBookmarkCollectionItemsAction::class)->execute($collection);
        });
    }

    /**
     * @return HasMany<BookmarkCollectionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BookmarkCollectionItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BookmarkCollectionStatus::class,
            'is_default' => 'boolean',
            'is_system' => 'boolean',
            'metadata' => 'array',
            'archived_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): BookmarkCollectionFactory
    {
        return BookmarkCollectionFactory::new();
    }
}
