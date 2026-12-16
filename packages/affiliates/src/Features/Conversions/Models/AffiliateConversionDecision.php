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
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property string $id
 * @property string $conversion_id
 * @property string $affiliate_id
 * @property string|null $program_policy_version_id
 * @property string|null $customer_assignment_id
 * @property string|null $attribution_reason
 * @property int $basis_minor
 * @property int $commission_minor
 * @property string $currency
 * @property array<string, mixed>|null $applied_rules
 * @property array<string, mixed>|null $excluded_rules
 * @property array<string, mixed>|null $fx_evidence
 * @property array<string, mixed>|null $maturity_evidence
 * @property array<string, mixed>|null $budget_evidence
 * @property array<string, mixed>|null $snapshot
 * @property string $replay_hash
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateConversionDecision extends Model
{
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'conversion_id',
        'affiliate_id',
        'program_policy_version_id',
        'customer_assignment_id',
        'attribution_reason',
        'basis_minor',
        'commission_minor',
        'currency',
        'applied_rules',
        'excluded_rules',
        'fx_evidence',
        'maturity_evidence',
        'budget_evidence',
        'snapshot',
        'replay_hash',
    ];

    protected $casts = [
        'basis_minor' => 'integer',
        'commission_minor' => 'integer',
        'applied_rules' => 'array',
        'excluded_rules' => 'array',
        'fx_evidence' => 'array',
        'maturity_evidence' => 'array',
        'budget_evidence' => 'array',
        'snapshot' => 'array',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.conversion_decisions', 'affiliate_conversion_decisions');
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

    /** @return BelongsTo<AffiliateConversion, $this> */
    public function conversion(): BelongsTo
    {
        return $this->belongsTo(AffiliateConversion::class, 'conversion_id');
    }

    protected static function booted(): void
    {
        static::creating(function (self $decision): void {
            if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                || $decision->owner_id !== null
                || ! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->autoAssignOnCreate) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner) {
                $decision->owner_type = $owner->getMorphClass();
                $decision->owner_id = $owner->getKey();
            }
        });

        static::updating(function (): void {
            throw new LogicException('Conversion decision records are immutable.');
        });

        static::deleting(function (): void {
            throw new LogicException('Conversion decision records cannot be deleted.');
        });
    }
}
