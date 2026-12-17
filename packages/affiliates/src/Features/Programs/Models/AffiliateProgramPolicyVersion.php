<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Models;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Models\Concerns\ScopesByProgramOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property string $id
 * @property string $program_id
 * @property int $version_number
 * @property string $status
 * @property CommissionType $commission_type
 * @property int $commission_value
 * @property int|null $cookie_lifetime_days
 * @property int|null $maturity_days
 * @property string|null $qualification_event
 * @property array<string, mixed>|null $terms_snapshot
 * @property CarbonImmutable|null $effective_from
 * @property CarbonImmutable|null $effective_until
 * @property CarbonImmutable|null $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateProgramPolicyVersion extends Model
{
    use HasUuids;
    use ScopesByProgramOwner;

    protected $fillable = [
        'program_id',
        'version_number',
        'status',
        'commission_type',
        'commission_value',
        'cookie_lifetime_days',
        'maturity_days',
        'qualification_event',
        'terms_snapshot',
        'effective_from',
        'effective_until',
        'published_at',
    ];

    protected $casts = [
        'version_number' => 'integer',
        'commission_type' => CommissionType::class,
        'commission_value' => 'integer',
        'cookie_lifetime_days' => 'integer',
        'maturity_days' => 'integer',
        'terms_snapshot' => 'array',
        'effective_from' => 'immutable_datetime',
        'effective_until' => 'immutable_datetime',
        'published_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.program_policy_versions', 'affiliate_program_policy_versions');
    }

    /** @return BelongsTo<AffiliateProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(AffiliateProgram::class);
    }

    public function isEffectiveAt(CarbonImmutable $at): bool
    {
        if (! in_array($this->status, ['active', 'superseded'], true)) {
            return false;
        }

        if ($this->effective_from !== null && $this->effective_from->greaterThan($at)) {
            return false;
        }

        return $this->effective_until === null || ! $this->effective_until->lessThanOrEqualTo($at);
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            if ($version->isDirty(['program_id', 'version_number'])) {
                throw new LogicException('Program policy version identity is immutable.');
            }

            if (! in_array($version->getOriginal('status'), ['active', 'superseded'], true)) {
                return;
            }

            if ($version->isDirty(['commission_type', 'commission_value', 'cookie_lifetime_days', 'maturity_days', 'qualification_event', 'terms_snapshot', 'effective_from', 'published_at'])) {
                throw new LogicException('Published program policy terms are immutable; publish a new version instead.');
            }

            if ($version->isDirty(['status', 'effective_until']) && ! (
                $version->getOriginal('status') === 'active'
                && $version->status === 'superseded'
                && $version->getOriginal('effective_until') === null
                && $version->effective_until !== null
                && $version->effective_from !== null
                && $version->effective_until->greaterThan($version->effective_from)
            )) {
                throw new LogicException('Published policy intervals can only be closed once by supersession.');
            }
        });

        static::deleting(function (self $version): void {
            if ($version->status === 'active' || $version->published_at !== null) {
                throw new LogicException('Published program policy versions cannot be deleted.');
            }
        });
    }
}
