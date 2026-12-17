<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Models;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $scope_type
 * @property string $scope_key
 * @property string|null $program_id
 * @property string|null $affiliate_id
 * @property string|null $campaign_key
 * @property string $currency
 * @property string $period_start
 * @property string $period_end
 * @property string $period_type
 * @property string|null $policy_version_id
 * @property int|null $policy_version_number
 * @property Carbon|null $policy_effective_from
 * @property int|null $ceiling_minor
 * @property int $committed_minor
 * @property int $released_minor
 * @property int|null $count_ceiling
 * @property int $committed_count
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateBudgetCommitment extends Model
{
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'scope_type',
        'scope_key',
        'program_id',
        'affiliate_id',
        'campaign_key',
        'currency',
        'period_start',
        'period_end',
        'period_type',
        'policy_version_id',
        'policy_version_number',
        'policy_effective_from',
        'ceiling_minor',
        'committed_minor',
        'released_minor',
        'count_ceiling',
        'committed_count',
    ];

    protected $casts = [
        'policy_version_number' => 'integer',
        'policy_effective_from' => 'immutable_datetime',
        'ceiling_minor' => 'integer',
        'committed_minor' => 'integer',
        'released_minor' => 'integer',
        'count_ceiling' => 'integer',
        'committed_count' => 'integer',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.budget_commitments', 'affiliate_budget_commitments');
    }

    public function scopeForOwner(Builder $query, Model | string | null $owner = OwnerContext::CURRENT, bool $includeGlobal = false): Builder
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return $query;
        }

        $includeGlobal = $includeGlobal && OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal;

        /** @var Builder<static> $scoped */
        $scoped = $this->baseScopeForOwner($query, $owner, $includeGlobal);

        return $scoped;
    }

    public function outstandingMinor(): int
    {
        return max(0, (int) $this->committed_minor - (int) $this->released_minor);
    }

    public function remainingMinor(): ?int
    {
        return $this->ceiling_minor === null ? null : max(0, (int) $this->ceiling_minor - $this->outstandingMinor());
    }

    public function remainingCount(): ?int
    {
        return $this->count_ceiling === null ? null : max(0, (int) $this->count_ceiling - (int) $this->committed_count);
    }

    protected static function booted(): void
    {
        static::creating(function (self $commitment): void {
            if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                || $commitment->owner_id !== null
                || ! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->autoAssignOnCreate) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner) {
                $commitment->owner_type = $owner->getMorphClass();
                $commitment->owner_id = $owner->getKey();
            }
        });
    }
}
