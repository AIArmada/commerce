<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One serialization row per program + currency budget bucket.
 *
 * All budget writers lock this row before appending movements or funding
 * entries, so the ledger stays append-only while balances are O(1) reads
 * instead of full-history row locks. The counters are reconciled from the
 * immutable rows when the bucket is first created and are advanced in the
 * same transaction as every append.
 *
 * @property string $id
 * @property string $program_id
 * @property string $currency
 * @property int $funded_minor
 * @property int $reserved_minor
 * @property int $net_spent_minor
 */
class RewardBudgetBucket extends Model
{
    use HasUuids;

    public function getTable(): string
    {
        return config('rewards.database.tables.budget_buckets', 'reward_budget_buckets');
    }

    protected $fillable = [
        'program_id',
        'currency',
        'funded_minor',
        'reserved_minor',
        'net_spent_minor',
    ];

    protected function casts(): array
    {
        return [
            'funded_minor' => 'integer',
            'reserved_minor' => 'integer',
            'net_spent_minor' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Reward budget buckets cannot be deleted.');
        });
    }
}
