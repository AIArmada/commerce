<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Changes\Models;

use AIArmada\Events\Database\Factories\EventUpdateItemFactory;
use AIArmada\Events\Platform\ScopesByEventOwner;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_update_id
 * @property string $field_key
 * @property mixed|null $old_value
 * @property mixed|null $new_value
 * @property int $sort_order
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EventUpdate $eventUpdate
 */
final class EventUpdateItem extends Model
{
    use HasFactory;
    use HasUuids;
    use ScopesByEventOwner;

    protected $fillable = [
        'event_update_id',
        'field_key',
        'old_value', 'new_value',
        'sort_order',
        'metadata',
    ];

    public function getTable(): string
    {
        return $this->table ?? config('events.database.tables.event_update_items', 'event_update_items');
    }

    protected function casts(): array
    {
        return [
            'old_value' => 'array',
            'new_value' => 'array',
            'sort_order' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<EventUpdate, $this>
     */
    public function eventUpdate(): BelongsTo
    {
        return $this->belongsTo(EventUpdate::class, 'event_update_id');
    }

    protected static function eventOwnerRelation(): string
    {
        return 'eventUpdate.event';
    }

    protected static function newFactory(): EventUpdateItemFactory
    {
        return EventUpdateItemFactory::new();
    }
}
