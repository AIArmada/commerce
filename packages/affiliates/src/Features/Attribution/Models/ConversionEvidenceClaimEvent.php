<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $claim_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property int $version
 * @property string $action_reference
 * @property string $terms_hash
 * @property string $action
 * @property string $actor_reference
 * @property string $status
 * @property string|null $evidence_reference
 * @property string|null $reason_code
 * @property int|null $verified_revenue_minor
 * @property string|null $verified_evidence_hash
 * @property CarbonImmutable|null $appeal_deadline
 * @property CarbonImmutable $created_at
 */
final class ConversionEvidenceClaimEvent extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'claim_id',
        'owner_type',
        'owner_id',
        'version',
        'action_reference',
        'terms_hash',
        'action',
        'actor_reference',
        'status',
        'evidence_reference',
        'reason_code',
        'verified_revenue_minor',
        'verified_evidence_hash',
        'appeal_deadline',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.conversion_evidence_claim_events', 'affiliate_conversion_evidence_claim_events');
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'verified_revenue_minor' => 'integer',
            'appeal_deadline' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Conversion evidence claim history is immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Conversion evidence claim history cannot be deleted.');
        });
    }
}
