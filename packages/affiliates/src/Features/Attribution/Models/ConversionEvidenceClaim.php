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
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $scope_reference
 * @property string $claimant_reference
 * @property string $external_reference
 * @property string $event_type
 * @property int $reported_minor
 * @property string $currency
 * @property string $submission_key
 * @property string $terms_hash
 * @property CarbonImmutable $response_deadline
 */
final class ConversionEvidenceClaim extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'owner_type',
        'owner_id',
        'scope_reference',
        'claimant_reference',
        'external_reference',
        'event_type',
        'reported_minor',
        'currency',
        'submission_key',
        'terms_hash',
        'response_deadline',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.conversion_evidence_claims', 'affiliate_conversion_evidence_claims');
    }

    protected function casts(): array
    {
        return [
            'reported_minor' => 'integer',
            'response_deadline' => 'immutable_datetime',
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
