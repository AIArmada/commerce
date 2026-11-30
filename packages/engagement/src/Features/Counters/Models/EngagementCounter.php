<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Counters\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Engagement\Database\Factories\EngagementCounterFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $counter_type
 * @property string $counter_key
 * @property int $count_value
 * @property CarbonImmutable|null $recalculated_at
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class EngagementCounter extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'engagement.owner';

    protected $fillable = [
        'subject_type',
        'subject_id',
        'counter_type',
        'counter_key',
        'count_value',
        'recalculated_at',
        'metadata',
    ];

    public function getTable(): string
    {
        return config('engagement.database.tables.engagement_counters', 'engagement_counters');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'count_value' => 'integer',
            'metadata' => 'array',
            'recalculated_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): EngagementCounterFactory
    {
        return EngagementCounterFactory::new();
    }
}
