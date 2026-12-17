<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Models;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;
use Throwable;

/**
 * @property string $id
 * @property string $affiliate_id
 * @property string|null $program_id
 * @property string $customer_type
 * @property string $customer_id
 * @property string $status
 * @property CarbonImmutable $assigned_at
 * @property CarbonImmutable|null $expires_at
 * @property int|null $conversion_limit
 * @property int $conversions_used
 * @property CarbonImmutable|null $terminated_at
 * @property string|null $termination_reason
 * @property array<string, mixed>|null $consent
 * @property array<string, mixed>|null $metadata
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateCustomerAssignment extends Model
{
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'affiliate_id',
        'program_id',
        'customer_type',
        'customer_id',
        'status',
        'assigned_at',
        'expires_at',
        'conversion_limit',
        'conversions_used',
        'terminated_at',
        'termination_reason',
        'consent',
        'metadata',
    ];

    protected $casts = [
        'assigned_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
        'conversion_limit' => 'integer',
        'conversions_used' => 'integer',
        'terminated_at' => 'immutable_datetime',
        'consent' => 'array',
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.customer_assignments', 'affiliate_customer_assignments');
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

    public function scopeUsableAt(Builder $query, CarbonImmutable $at): Builder
    {
        $instant = $at->utc()->format('Y-m-d H:i:s.uP');
        $status = $this->qualifyColumn('status');
        $expiresAt = $this->qualifyColumn('expires_at');
        $terminatedAt = $this->qualifyColumn('terminated_at');
        $conversionLimit = $this->qualifyColumn('conversion_limit');
        $conversionsUsed = $this->qualifyColumn('conversions_used');

        return $query
            ->where($this->qualifyColumn('assigned_at'), '<=', $instant)
            ->where(static function (Builder $byStatus) use ($status, $expiresAt, $terminatedAt, $instant): void {
                $byStatus->where($status, 'active')
                    ->orWhere(static function (Builder $expired) use ($status, $expiresAt, $instant): void {
                        $expired->where($status, 'expired')
                            ->whereNotNull($expiresAt)
                            ->where($expiresAt, '>', $instant);
                    })
                    ->orWhere(static function (Builder $terminated) use ($status, $terminatedAt, $instant): void {
                        $terminated->where($status, 'terminated')
                            ->whereNotNull($terminatedAt)
                            ->where($terminatedAt, '>', $instant);
                    });
            })
            ->where(static function (Builder $notTerminated) use ($terminatedAt, $instant): void {
                $notTerminated->whereNull($terminatedAt)
                    ->orWhere($terminatedAt, '>', $instant);
            })
            ->where(static function (Builder $notExpired) use ($expiresAt, $instant): void {
                $notExpired->whereNull($expiresAt)
                    ->orWhere($expiresAt, '>', $instant);
            })
            ->where(static function (Builder $withinLimit) use ($conversionLimit, $conversionsUsed): void {
                $withinLimit->whereNull($conversionLimit)
                    ->orWhereColumn($conversionsUsed, '<', $conversionLimit);
            });
    }

    public function isUsableAt(CarbonImmutable $at): bool
    {
        if ($this->assigned_at->greaterThan($at)) {
            return false;
        }

        if ($this->status === 'terminated') {
            if ($this->terminated_at === null || ! $this->terminated_at->greaterThan($at)) {
                return false;
            }
        } elseif ($this->status !== 'active' && ! ($this->status === 'expired' && $this->expires_at !== null && $this->expires_at->greaterThan($at))) {
            return false;
        }

        if ($this->terminated_at !== null && ! $this->terminated_at->greaterThan($at)) {
            return false;
        }

        if ($this->expires_at !== null && ! $this->expires_at->greaterThan($at)) {
            return false;
        }

        return $this->conversion_limit === null || $this->conversions_used < $this->conversion_limit;
    }

    public function hasValidConsentAt(CarbonImmutable $at): bool
    {
        return self::consentIsValid($this->consent, $at);
    }

    public static function consentIsValid(mixed $consent, CarbonImmutable $at): bool
    {
        if (! (bool) config('affiliates.customer_attribution.require_consent', true)) {
            return true;
        }

        if (! is_array($consent) || $consent === []) {
            return false;
        }

        $givenAt = self::parseConsentTime($consent['given_at'] ?? null);

        if ($givenAt === null || $givenAt->greaterThan($at)) {
            return false;
        }

        $source = $consent['source'] ?? null;

        if (! is_string($source) || mb_trim($source) === '') {
            return false;
        }

        if (array_key_exists('withdrawn_at', $consent) && $consent['withdrawn_at'] !== null) {
            $withdrawnAt = self::parseConsentTime($consent['withdrawn_at']);

            if ($withdrawnAt === null || ! $withdrawnAt->greaterThan($at)) {
                return false;
            }
        }

        return true;
    }

    private static function parseConsentTime(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value) || mb_trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    protected static function booted(): void
    {
        static::creating(function (self $assignment): void {
            self::assignOwner($assignment);
        });

        static::updating(function (self $assignment): void {
            if ($assignment->isDirty(['affiliate_id', 'program_id', 'customer_type', 'customer_id', 'assigned_at', 'owner_type', 'owner_id'])) {
                throw new LogicException('Customer assignment identity is immutable; terminate and assign anew to reassign.');
            }
        });
    }

    private static function assignOwner(self $assignment): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled || $assignment->owner_id !== null) {
            return;
        }

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->autoAssignOnCreate) {
            return;
        }

        $owner = OwnerContext::resolve();

        if ($owner) {
            $assignment->owner_type = $owner->getMorphClass();
            $assignment->owner_id = $owner->getKey();
        }
    }
}
