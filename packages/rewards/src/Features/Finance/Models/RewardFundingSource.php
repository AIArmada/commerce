<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Rewards\Database\Factories\RewardFundingSourceFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One confirmed funding source (bank receipt, grant letter, treasury
 * reference), identified per owner by source_ref + currency. Programs in
 * the same owner scope draw bounded allocations from sources; the source
 * total is the overallocation ceiling across every program. Immutable
 * after creation.
 *
 * @property array<string, mixed>|null $evidence
 * @property CarbonImmutable|null $funded_at
 * @property string $id
 * @property string|null $owner_type
 * @property string|int|null $owner_id
 * @property string $owner_key
 * @property string $source_ref
 * @property string $currency
 * @property int $amount_minor
 * @property array|null $evidence
 * @property string $funded_by_type
 * @property string|null $funded_by_id
 * @property string $funded_by_role
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RewardFundingSource extends Model
{
    /** @use HasFactory<RewardFundingSourceFactory> */
    use HasFactory;

    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'rewards.owner';

    protected static bool $ownerScopeEnabledByDefault = true;

    public function getTable(): string
    {
        return config('rewards.database.tables.funding_sources', 'reward_funding_sources');
    }

    protected $fillable = [
        'owner_type',
        'owner_id',
        'source_ref',
        'currency',
        'amount_minor',
        'evidence',
        'funded_by_type',
        'funded_by_id',
        'funded_by_role',
        'funded_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'evidence' => 'array',
            'funded_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (RewardFundingSource $source): void {
            $ownerType = $source->getAttribute('owner_type');
            $ownerId = $source->getAttribute('owner_id');

            $source->forceFill([
                'owner_key' => $ownerType === null || $ownerId === null
                    ? 'global'
                    : hash('sha256', (string) $ownerType . '|' . (string) $ownerId),
            ]);
        });

        static::updating(static function (): void {
            throw new LogicException('Reward funding sources are immutable; record a correcting source instead.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Reward funding sources cannot be deleted.');
        });
    }

    protected static function newFactory(): RewardFundingSourceFactory
    {
        return RewardFundingSourceFactory::new();
    }
}
