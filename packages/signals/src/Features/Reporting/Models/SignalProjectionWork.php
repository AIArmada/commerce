<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable|null $session_started_at
 */
final class SignalProjectionWork extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'signals.owner';

    protected $fillable = ['id', 'tracked_property_id', 'owner_type', 'owner_id', 'occurred_at', 'session_started_at'];

    protected $casts = ['occurred_at' => 'immutable_datetime', 'session_started_at' => 'immutable_datetime'];

    public function getTable(): string
    {
        return config('signals.database.tables.projection_work', config('signals.database.table_prefix', 'signal_') . 'projection_work');
    }
}
