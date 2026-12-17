<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Models;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property string $id
 * @property string $kind
 * @property string $status
 * @property string|null $conversion_id
 * @property string|null $affiliate_id
 * @property string|null $external_reference
 * @property string $idempotency_key
 * @property string|null $evidence_hash
 * @property array<string, mixed>|null $expected
 * @property array<string, mixed>|null $actual
 * @property string|null $evidence_claim_id
 * @property CarbonImmutable|null $resolved_at
 * @property array<string, mixed>|null $resolution
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateReconciliationDiscrepancy extends Model
{
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'kind',
        'status',
        'conversion_id',
        'affiliate_id',
        'external_reference',
        'idempotency_key',
        'evidence_hash',
        'expected',
        'actual',
        'evidence_claim_id',
        'resolved_at',
        'resolution',
    ];

    protected $casts = [
        'expected' => 'array',
        'actual' => 'array',
        'resolution' => 'array',
        'resolved_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.reconciliation_discrepancies', 'affiliate_reconciliation_discrepancies');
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

    protected static function booted(): void
    {
        static::creating(function (self $discrepancy): void {
            if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                || $discrepancy->owner_id !== null
                || ! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->autoAssignOnCreate) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner) {
                $discrepancy->owner_type = $owner->getMorphClass();
                $discrepancy->owner_id = $owner->getKey();
            }
        });

        static::updating(function (self $discrepancy): void {
            if ($discrepancy->isDirty(['kind', 'idempotency_key', 'external_reference', 'affiliate_id', 'owner_type', 'owner_id'])) {
                throw new LogicException('Reconciliation discrepancy identity is immutable.');
            }
        });
    }
}
