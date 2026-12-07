<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Models;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Events\Data\EventSeriesVisibility;
use AIArmada\Events\Database\Factories\EventSeriesFactory;
use AIArmada\Events\Features\Catalog\Actions\DeleteSeriesDependents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $title
 * @property string $slug
 * @property string|null $description
 * @property string $series_type
 * @property string $status
 * @property EventSeriesVisibility $visibility
 * @property bool $is_dynamic
 * @property mixed|null $dynamic_rule_json
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EventSeries extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'events.owner';

    protected $fillable = [
        'title', 'slug', 'description',
        'series_type', 'status', 'visibility',
        'is_dynamic', 'dynamic_rule_json',
        'metadata',
    ];

    public function getTable(): string
    {
        return $this->table ?? config('events.database.tables.event_series', 'event_series');
    }

    protected static function booted(): void
    {
        static::deleting(function (EventSeries $series): void {
            app(DeleteSeriesDependents::class)->handle($series);
        });
    }

    public function delete(): bool
    {
        if (! $this->exists) {
            return false;
        }

        return $this->getConnection()->transaction(function (): bool {
            $locked = OwnerScopeOverride::withoutIncludeGlobal(fn () => $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first());

            if ($locked === null) {
                return false;
            }

            if (! parent::delete()) {
                throw new RuntimeException('Event series deletion was vetoed.');
            }

            return true;
        });
    }

    protected function casts(): array
    {
        return [
            'visibility' => EventSeriesVisibility::class,
            'is_dynamic' => 'boolean',
            'dynamic_rule_json' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublic(Builder $query): Builder
    {
        return $query->where('visibility', EventSeriesVisibility::Public->value);
    }

    public function isPubliclyVisible(): bool
    {
        return $this->visibility === EventSeriesVisibility::Public;
    }

    /**
     * @return HasMany<EventSeriesItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(EventSeriesItem::class);
    }

    /**
     * @return HasMany<EventSeriesRule, $this>
     */
    public function rules(): HasMany
    {
        return $this->hasMany(EventSeriesRule::class);
    }

    protected static function newFactory(): EventSeriesFactory
    {
        return EventSeriesFactory::new();
    }
}
