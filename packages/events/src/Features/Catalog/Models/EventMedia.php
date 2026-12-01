<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Models;

use AIArmada\Events\Database\Factories\EventMediaFactory;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Events\Platform\ScopesByEventOwner;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_id
 * @property string|null $event_occurrence_id
 * @property string|null $event_session_id
 * @property string $media_type
 * @property string|null $usage_type
 * @property string|null $url
 * @property string|null $title
 * @property string|null $caption
 * @property string|null $alt_text
 * @property string $visibility
 * @property int $sort_order
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class EventMedia extends Model
{
    use HasFactory;
    use HasUuids;
    use ScopesByEventOwner;

    protected $fillable = [
        'event_id', 'event_occurrence_id', 'event_session_id',
        'media_type', 'usage_type',
        'url',
        'title', 'caption', 'alt_text',
        'visibility', 'sort_order',
        'metadata',
    ];

    public function getTable(): string
    {
        return $this->table ?? config('events.database.tables.event_media', 'event_media');
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        /** @var class-string<Event> $eventClass */
        $eventClass = ModelResolver::eventClass();

        return $this->belongsTo($eventClass, 'event_id');
    }

    protected static function newFactory(): EventMediaFactory
    {
        return EventMediaFactory::new();
    }
}
