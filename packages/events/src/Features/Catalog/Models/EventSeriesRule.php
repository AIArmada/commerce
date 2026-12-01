<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Models;

use AIArmada\Events\Database\Factories\EventSeriesRuleFactory;
use AIArmada\Events\Platform\ScopesByEventOwner;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_series_id
 * @property string $rule_type
 * @property string|null $operator
 * @property string|null $value
 * @property mixed|null $value_json
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class EventSeriesRule extends Model
{
    use HasFactory;
    use HasUuids;
    use ScopesByEventOwner;

    protected $fillable = [
        'event_series_id',
        'rule_type', 'operator', 'value', 'value_json',
        'metadata',
    ];

    public function getTable(): string
    {
        return $this->table ?? config('events.database.tables.event_series_rules', 'event_series_rules');
    }

    protected function casts(): array
    {
        return [
            'value_json' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<EventSeries, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(EventSeries::class, 'event_series_id');
    }

    /**
     * @return class-string<EventSeries>
     */
    protected static function eventOwnerRootClass(): string
    {
        return EventSeries::class;
    }

    protected static function eventOwnerRelation(): string
    {
        return 'series';
    }

    protected static function newFactory(): EventSeriesRuleFactory
    {
        return EventSeriesRuleFactory::new();
    }
}
