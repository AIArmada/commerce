<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Models;

use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionIntegrity;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReferenceReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutEventHistory;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReservationReader;
use AIArmada\Affiliates\Features\Payouts\States\PayoutStatus;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Support\PayerReference;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use InvalidArgumentException;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\ModelStates\HasStates;

/**
 * @property string $id
 * @property string $reference
 * @property string $payer_reference
 * @property string|null $affiliate_payout_operation_id
 * @property PayoutStatus $status
 * @property int $total_minor
 * @property int $conversion_count
 * @property string $currency
 * @property string|null $payee_type
 * @property string|null $payee_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property array<string, mixed>|null $metadata
 * @property string|null $settlement_confirmation_key
 * @property array<string, mixed>|null $settlement_evidence
 * @property CarbonInterface|null $scheduled_at
 * @property CarbonInterface|null $paid_at
 * @property CarbonInterface|null $failed_at
 * @property CarbonInterface|null $cancelled_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property string|null $external_reference
 * @property-read Model|null $payee
 * @property-read Model|null $owner
 */
class AffiliatePayout extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasStates;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'reference',
        'payer_reference',
        'affiliate_payout_operation_id',
        'status',
        'total_minor',
        'conversion_count',
        'currency',
        'metadata',
        'external_reference',
        'payee_type',
        'payee_id',
        'scheduled_at',
        'paid_at',
        'failed_at',
        'cancelled_at',
    ];

    protected function getActivityLogName(): string
    {
        return 'affiliates';
    }

    protected $casts = [
        'status' => PayoutStatus::class,
        'metadata' => 'array',
        'settlement_evidence' => 'array',
        'scheduled_at' => 'immutable_datetime',
        'paid_at' => 'immutable_datetime',
        'failed_at' => 'immutable_datetime',
        'cancelled_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return $this->table ?? config('affiliates.database.tables.payouts', parent::getTable());
    }

    /**
     * Polymorphic payee (typically an Affiliate).
     *
     * @return MorphTo<Model, $this>
     */
    public function payee(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Fail loud when linked conversions span currencies.
     *
     * Each payout reserves exactly one per-currency balance, so mixed legs
     * are corrupt data: actions check before attaching, this guard catches
     * every other write path (console, Filament, raw queries replayed
     * through the model).
     */
    public function assertHomogeneousConversions(): void
    {
        $expected = mb_strtoupper((string) $this->currency);

        $currencies = app(PayoutConversionIntegrity::class)->currencies(
            (string) $this->getKey(),
            spl_object_id($this->getConnection()),
        );
        $foreign = array_filter($currencies, static fn (string $code): bool => $code !== $expected);

        if ($foreign !== []) {
            throw new InvalidArgumentException(sprintf(
                'Payout [%s] is %s but links %s conversions: a payout must use the same currency as its conversions.',
                (string) $this->getKey(),
                $expected,
                implode(',', $foreign),
            ));
        }
    }

    /**
     * Fail loud when linked conversions do not belong to this payout's affiliate.
     */
    public function assertSingleAffiliateConversions(
        ?string $candidateAffiliateId = null,
        ?string $existingConversionId = null,
        Model | string | null $owner = OwnerContext::CURRENT,
    ): void {
        $affiliateIds = collect(app(PayoutConversionIntegrity::class)->affiliateIds(
            (string) $this->getKey(),
            spl_object_id($this->getConnection()),
            $existingConversionId,
        ));

        if ($candidateAffiliateId !== null) {
            $affiliateIds->push($candidateAffiliateId);
        }

        $expectedAffiliateId = null;

        if ($this->affiliate_payout_operation_id !== null) {
            $scope = $owner === OwnerContext::CURRENT ? OwnerContext::resolveConfigured(static::ownerScopeConfig()) : $owner;
            $expectedAffiliateId = app(PayoutReservationReader::class)->affiliateIdForOperation(
                $this->affiliate_payout_operation_id,
                $scope instanceof Model ? $scope->getMorphClass() : null,
                $scope instanceof Model ? (string) $scope->getKey() : null,
                spl_object_id($this->getConnection()),
            );

            if ($expectedAffiliateId === null) {
                throw new InvalidArgumentException(sprintf(
                    'Payout [%s] has no operation in the requested owner scope.',
                    (string) $this->getKey(),
                ));
            }
        }

        $profiles = app(AffiliateProfileReader::class);

        if ($expectedAffiliateId !== null) {
            if (! $profiles->matchesMorphType($this->payee_type) || $this->payee_id !== $expectedAffiliateId) {
                throw new InvalidArgumentException('Payout payee does not match its reservation affiliate.');
            }
        }

        $payeeId = $this->payee_id;

        if ($expectedAffiliateId === null && $payeeId !== null && $profiles->matchesMorphType($this->payee_type)) {
            $resolve = fn (): ?string => app(AffiliateReferenceReader::class)->ownerReference(
                $payeeId,
                spl_object_id($this->getConnection()),
            )?->id;

            if ($owner === OwnerContext::CURRENT) {
                $expectedAffiliateId = $resolve();
            } elseif ($owner instanceof Model || $owner === null) {
                $expectedAffiliateId = OwnerContext::withOwner($owner, $resolve);
            }
        }

        if ($expectedAffiliateId !== null) {
            $affiliateIds->push($expectedAffiliateId);
        }

        $affiliateIds = $affiliateIds
            ->map(static fn (mixed $affiliateId): string => (string) $affiliateId)
            ->filter(static fn (string $affiliateId): bool => $affiliateId !== '')
            ->unique();

        if ($affiliateIds->count() > 1) {
            throw new InvalidArgumentException(sprintf(
                'Payout [%s] links conversions across %d affiliates; a payout must belong to one affiliate.',
                (string) $this->getKey(),
                $affiliateIds->count(),
            ));
        }
    }

    protected static function booted(): void
    {
        static::creating(function (self $payout): void {
            $payout->payer_reference = PayerReference::forRecord($payout->getAttribute('payer_reference'));

            if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                return;
            }

            if ($payout->owner_id !== null) {
                return;
            }

            if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->autoAssignOnCreate) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner) {
                $payout->owner_type = $owner->getMorphClass();
                $payout->owner_id = $owner->getKey();
            }
        });

        static::deleting(function (self $payout): void {
            if (! $payout->status->equals(PendingPayout::class)
                || (int) $payout->total_minor !== 0
                || (int) $payout->conversion_count !== 0
                || $payout->external_reference !== null
                || $payout->affiliate_payout_operation_id !== null
                || app(PayoutReservationReader::class)->hasOperations((string) $payout->getKey(), spl_object_id($payout->getConnection()))
                || app(PayoutConversionIntegrity::class)->hasConversions((string) $payout->getKey(), spl_object_id($payout->getConnection()))
                || app(PayoutEventHistory::class)->hasEvents((string) $payout->getKey())) {
                throw new InvalidArgumentException('A payout with financial, processing or event history cannot be deleted directly.');
            }
        });

        static::saving(function (self $payout): void {
            if ($payout->exists && $payout->getRawOriginal('settlement_confirmation_key') !== null
                && $payout->isDirty(['settlement_confirmation_key', 'settlement_evidence', 'external_reference'])) {
                throw new LogicException('Verified payout settlement evidence is immutable.');
            }

            if ($payout->exists && $payout->isDirty('payer_reference')) {
                throw new LogicException('Payout legal payer is immutable.');
            }

            if ($payout->exists && $payout->getRawOriginal('affiliate_payout_operation_id') !== null
                && $payout->isDirty(['affiliate_payout_operation_id', 'payee_type', 'payee_id', 'total_minor', 'conversion_count', 'currency', 'owner_type', 'owner_id'])) {
                throw new LogicException('Bound payout reservation identity is immutable.');
            }

            if (! $payout->exists || ! $payout->isDirty('currency')) {
                return;
            }

            $payout->assertHomogeneousConversions();
        });
    }

    public function isFailed(): bool
    {
        return $this->failed_at !== null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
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
}
