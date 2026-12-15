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
 * @property string $event_id
 * @property string $claim_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $scope_reference
 * @property int $version
 * @property string $action
 * @property string $status
 * @property CarbonImmutable|null $acknowledged_at
 * @property string|null $delivery_token
 * @property CarbonImmutable|null $delivery_available_at
 * @property int $delivery_attempts
 */
final class ConversionEvidenceClaimNotification extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'event_id',
        'claim_id',
        'owner_type',
        'owner_id',
        'scope_reference',
        'version',
        'action',
        'status',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.conversion_evidence_claim_notifications', 'affiliate_conversion_evidence_claim_notifications');
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'acknowledged_at' => 'immutable_datetime',
            'delivery_available_at' => 'immutable_datetime',
            'delivery_attempts' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $notification): void {
            if ($notification->isDirty(['id', 'event_id', 'claim_id', 'owner_type', 'owner_id', 'scope_reference', 'version', 'action', 'status'])
                || ($notification->getOriginal('acknowledged_at') !== null && $notification->isDirty('acknowledged_at'))) {
                throw new LogicException('Claim notification identity and acknowledgment are immutable.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Claim notification history cannot be deleted.');
        });
    }
}
