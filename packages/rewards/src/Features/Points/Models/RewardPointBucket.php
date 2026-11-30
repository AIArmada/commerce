<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One serialization row per recipient + family + unit point bucket.
 *
 * Every point ledger writer locks this row before touching lots or
 * movements, so sequence allocation and overflow checks are O(1) and
 * concurrent first credits cannot both mint seq 1. The counters are
 * reconciled from immutable lots when the bucket is first created and are
 * advanced in the same transaction as each new lot.
 *
 * @property string $id
 * @property string $owner_scope
 * @property string $recipient_type
 * @property string $recipient_id
 * @property string $family_key
 * @property string $unit
 * @property int $credited_points
 * @property int $seq
 */
class RewardPointBucket extends Model
{
    use HasUuids;

    public function getTable(): string
    {
        return config('rewards.database.tables.point_buckets', 'reward_point_buckets');
    }

    protected $fillable = [
        'owner_scope',
        'recipient_type',
        'recipient_id',
        'family_key',
        'unit',
        'credited_points',
        'seq',
    ];

    protected function casts(): array
    {
        return [
            'credited_points' => 'integer',
            'seq' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Reward point buckets cannot be deleted.');
        });
    }
}
