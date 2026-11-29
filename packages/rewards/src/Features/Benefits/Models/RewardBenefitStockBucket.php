<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Benefits\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One serialization and O(1) balance row per benefit catalog item.
 *
 * Stock writers hold the item row first, then this bucket, then append one
 * immutable movement. The counters are reconciled from movement history
 * when the bucket is first created and advanced in the same transaction as
 * every append, so availability reads never lock or hydrate history.
 *
 * @property string $id
 * @property string $item_id
 * @property int $reserved_units
 * @property int $consumed_units
 * @property int $restocked_units
 */
class RewardBenefitStockBucket extends Model
{
    use HasUuids;

    public function getTable(): string
    {
        return config('rewards.database.tables.benefit_stock_buckets', 'reward_benefit_stock_buckets');
    }

    protected $fillable = [
        'item_id',
        'reserved_units',
        'consumed_units',
        'restocked_units',
    ];

    protected function casts(): array
    {
        return [
            'reserved_units' => 'integer',
            'consumed_units' => 'integer',
            'restocked_units' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Reward benefit stock buckets cannot be deleted.');
        });
    }
}
