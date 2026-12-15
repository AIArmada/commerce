<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Models;

use AIArmada\Affiliates\Support\PayerReference;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property string $id
 * @property string $affiliate_id
 * @property string $payer_reference
 * @property string|null $affiliate_payout_id
 * @property string $operation_key
 * @property string $status
 * @property int $amount_minor
 * @property string $currency
 * @property int|null $payout_sequence
 * @property string|null $provider_method_type
 * @property string|null $provider_route_reference
 * @property string|null $provider_method_fingerprint
 * @property array{id: string, details: array<string, mixed>}|null $provider_method_snapshot
 * @property string|null $provider_reference
 * @property string|null $last_error_code
 * @property Carbon $claimed_at
 * @property Carbon|null $lease_expires_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $funds_released_at
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read AffiliatePayout|null $payout
 */
final class AffiliatePayoutOperation extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'affiliate_id',
        'payer_reference',
        'affiliate_payout_id',
        'operation_key',
        'status',
        'amount_minor',
        'currency',
        'payout_sequence',
        'provider_method_type',
        'provider_route_reference',
        'provider_method_fingerprint',
        'provider_method_snapshot',
        'provider_reference',
        'last_error_code',
        'claimed_at',
        'lease_expires_at',
        'completed_at',
        'funds_released_at',
    ];

    protected $hidden = ['provider_reference', 'provider_method_snapshot'];

    protected static function booted(): void
    {
        static::creating(function (self $operation): void {
            $operation->payer_reference = PayerReference::forRecord($operation->getAttribute('payer_reference'));
        });

        static::updating(function (self $operation): void {
            foreach (['provider_method_type', 'provider_route_reference', 'provider_method_fingerprint', 'provider_method_snapshot'] as $field) {
                if ($operation->getRawOriginal($field) !== null && $operation->isDirty($field)) {
                    throw new LogicException('Claimed payout provider routing is immutable.');
                }
            }

            if ($operation->getRawOriginal('provider_reference') !== null && $operation->isDirty('provider_reference')) {
                throw new LogicException('Recorded payout provider reference is immutable.');
            }

            if ($operation->getRawOriginal('affiliate_payout_id') !== null && $operation->isDirty('affiliate_payout_id')) {
                throw new LogicException('Bound payout operation identity is immutable.');
            }

            if ($operation->getRawOriginal('payout_sequence') !== null
                && $operation->isDirty(['affiliate_id', 'operation_key', 'amount_minor', 'currency', 'payout_sequence', 'owner_type', 'owner_id'])) {
                throw new LogicException('Claimed payout reservation terms are immutable.');
            }

            if ($operation->isDirty('payer_reference')) {
                throw new LogicException('Payout operation legal payer is immutable.');
            }
        });
    }

    /** @return array<string, mixed> */
    public function frozenMethodDetails(): array
    {
        $snapshot = $this->provider_method_snapshot;

        if ($snapshot === null || $this->provider_method_fingerprint === null
            || ! hash_equals($this->provider_method_fingerprint, hash('sha256', json_encode([$snapshot['id'], $snapshot['details']], JSON_THROW_ON_ERROR)))) {
            throw new LogicException('Claimed payout provider destination is missing or invalid.');
        }

        return $snapshot['details'];
    }

    public function getTable(): string
    {
        return $this->table ?? config('affiliates.database.tables.payout_operations', 'affiliate_payout_operations');
    }

    /** @return BelongsTo<AffiliatePayout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(AffiliatePayout::class, 'affiliate_payout_id');
    }

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'payout_sequence' => 'integer',
            'provider_method_snapshot' => 'encrypted:array',
            'claimed_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'funds_released_at' => 'immutable_datetime',
        ];
    }
}
