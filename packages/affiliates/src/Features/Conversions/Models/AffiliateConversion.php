<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Models;

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Data\CommissionPayerContext;
use AIArmada\Affiliates\Exceptions\OpenPayoutReservationException;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionPolicyGate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAccountingReader;
use AIArmada\Affiliates\Support\PayerReference;
use AIArmada\CommerceSupport\Contracts\ExchangeRateProvider;
use AIArmada\CommerceSupport\Contracts\ExchangeRateTableProvider;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use AIArmada\CommerceSupport\Support\CurrencyMinorMath;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Spatie\ModelStates\HasStates;

/**
 * @property string $id
 * @property string $affiliate_id
 * @property string $payer_reference
 * @property string|null $affiliate_attribution_id
 * @property string|null $affiliate_payout_id
 * @property list<string>|null $released_payout_ids
 * @property string $affiliate_code
 * @property string|null $affiliate_program_id
 * @property string|null $participation_grant_id
 * @property string|null $accepted_external_leg_id
 * @property string|null $program_policy_version_id
 * @property string|null $customer_assignment_id
 * @property string|null $customer_type
 * @property string|null $customer_id
 * @property string|null $budget_commitment_id
 * @property string|null $budget_currency
 * @property string|null $budget_rate
 * @property int $budget_requested_minor
 * @property int $budget_requested_count
 * @property int $budget_reserved_minor
 * @property int $budget_reserved_count
 * @property int $budget_committed_minor
 * @property int $budget_committed_count
 * @property string|null $subject_type
 * @property string|null $subject_key
 * @property string|null $subject_id
 * @property string|null $subject_instance
 * @property string|null $subject_title_snapshot
 * @property string|null $voucher_code
 * @property array<string, mixed>|null $commission_override
 * @property list<array<string, mixed>>|null $upline_levels
 * @property string|null $external_reference
 * @property string|null $verified_correction_key
 * @property string|null $posting_event_key
 * @property string|null $posting_payload_hash
 * @property int|null $posting_allocation_index
 * @property int|null $posting_allocation_count
 * @property string|null $idempotency_key
 * @property string|null $performance_bonus_key
 * @property string $event_type
 * @property string|null $parent_conversion_id
 * @property string|null $conversion_type
 * @property int $subtotal_minor
 * @property int $value_minor
 * @property int $commission_minor
 * @property int $held_minor
 * @property string $commission_currency
 * @property string|null $commission_rate_to_base
 * @property string|null $commission_rate_base
 * @property ConversionStatus $status
 * @property string|null $source_scope
 * @property string|null $source_ref
 * @property string|null $affiliate_promotion_code_id
 * @property string|null $affiliate_link_id
 * @property string|null $sharer_user_id
 * @property string|null $actor_user_id
 * @property string|null $origin
 * @property string|null $channel
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property array<string, mixed>|null $metadata
 * @property CarbonInterface|null $occurred_at
 * @property CarbonInterface|null $approved_at
 * @property CarbonInterface|null $rejected_at
 * @property CarbonInterface|null $reversed_at
 * @property CarbonInterface|null $paid_at
 * @property CarbonInterface|null $qualified_at
 * @property CarbonInterface|null $mature_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class AffiliateConversion extends Model
{
    public bool $skipAutoApproval = false;

    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasStates;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    protected $fillable = [
        'affiliate_id',
        'payer_reference',
        'affiliate_code',
        'affiliate_attribution_id',
        'affiliate_payout_id',
        'affiliate_program_id',
        'program_policy_version_id',
        'customer_assignment_id',
        'customer_type',
        'customer_id',
        'budget_commitment_id',
        'budget_currency',
        'budget_rate',
        'budget_requested_minor',
        'budget_requested_count',
        'budget_reserved_minor',
        'budget_reserved_count',
        'budget_committed_minor',
        'budget_committed_count',
        'subject_type',
        'subject_key',
        'subject_id',
        'subject_instance',
        'subject_title_snapshot',
        'voucher_code',
        'commission_override',
        'upline_levels',
        'external_reference',
        'idempotency_key',
        'verified_correction_key',
        'performance_bonus_key',
        'conversion_type',
        'event_type',
        'parent_conversion_id',
        'subtotal_minor',
        'value_minor',
        'commission_minor',
        'commission_currency',
        'commission_rate_to_base',
        'commission_rate_base',
        'affiliate_link_id',
        'affiliate_promotion_code_id',
        'source_scope',
        'source_ref',
        'sharer_user_id',
        'actor_user_id',
        'origin',
        'status',
        'channel',
        'metadata',
        'occurred_at',
        'qualified_at',
        'mature_at',
        'approved_at',
        'rejected_at',
        'reversed_at',
        'paid_at',
    ];

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_conversion_id');
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_conversion_id');
    }

    /** @return HasMany<AffiliateConversionLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(AffiliateConversionLine::class, 'conversion_id');
    }

    /** @return HasOne<AffiliateConversionDecision, $this> */
    public function decision(): HasOne
    {
        return $this->hasOne(AffiliateConversionDecision::class, 'conversion_id');
    }

    public function toData(): AffiliateConversionData
    {
        return new AffiliateConversionData(
            id: (string) $this->getKey(),
            affiliateId: (string) $this->affiliate_id,
            affiliateCode: (string) $this->affiliate_code,
            subjectType: $this->subject_type,
            subjectKey: $this->subject_key,
            subjectInstance: $this->subject_instance,
            subjectTitleSnapshot: $this->subject_title_snapshot,
            voucherCode: $this->voucher_code,
            affiliateProgramId: $this->affiliate_program_id,
            uplineLevels: $this->upline_levels,
            externalReference: $this->external_reference,
            subtotalMinor: (int) $this->subtotal_minor,
            valueMinor: (int) $this->value_minor,
            commissionMinor: (int) $this->commission_minor,
            commissionCurrency: (string) $this->commission_currency,
            conversionType: $this->conversion_type,
            status: $this->status->getValue(),
            occurredAt: $this->occurred_at,
            ownerType: $this->owner_type,
            ownerId: $this->owner_id,
            metadata: $this->metadata,
        );
    }

    public function getTable(): string
    {
        return $this->table ?? config('affiliates.database.tables.conversions', parent::getTable());
    }

    /**
     * Refuse to leave Approved while an open payout reserves this row.
     *
     * The payout lookup is unscoped by id and non-locking: scope
     * visibility must not change reservation facts, and completion
     * couples through the payout lock plus an Approved-only count
     * check, so a raced reversal fails closed instead of deadlocking.
     */
    public function hasOpenPayoutReservation(): bool
    {
        return $this->affiliate_payout_id !== null && app(PayoutAccountingReader::class)->isOpen(
            $this->affiliate_payout_id,
            spl_object_id($this->getConnection()),
        );
    }

    public function assertNotReservedByOpenPayout(): void
    {
        if (! $this->hasOpenPayoutReservation()) {
            return;
        }

        throw new OpenPayoutReservationException(sprintf(
            'Conversion [%s] is reserved by open payout [%s]; cancel or fail that payout first to release the funds.',
            (string) $this->getKey(),
            (string) $this->affiliate_payout_id,
        ));
    }

    /** @return Builder<self> */
    public function dependentUplines(): Builder
    {
        $query = self::query()->withoutOwnerScope()
            ->where('channel', 'upline')
            ->where('affiliate_program_id', $this->affiliate_program_id)
            ->where('metadata->base_conversion', (string) $this->getKey())
            ->where('owner_type', $this->owner_type)
            ->where('owner_id', $this->owner_id)
            ->where('payer_reference', $this->payer_reference)
            ->where('commission_currency', $this->commission_currency)
            ->whereNull('parent_conversion_id');

        if ($this->program_policy_version_id === null) {
            $query->whereNull('program_policy_version_id');
        } else {
            $query->where('program_policy_version_id', $this->program_policy_version_id);
        }

        return $query;
    }

    public function assertNoOpenDependentPayouts(): void
    {
        if ($this->channel === 'upline') {
            return;
        }

        foreach ($this->dependentUplines()->orderBy('id')->lockForUpdate()->get() as $upline) {
            $upline->assertNotReservedByOpenPayout();

            foreach ($upline->children()->where('conversion_type', 'adjustment')->orderBy('id')->lockForUpdate()->get() as $adjustment) {
                $adjustment->assertNotReservedByOpenPayout();
            }
        }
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
        static::updating(function (self $conversion): void {
            if ($conversion->isDirty('released_payout_ids')) {
                throw new LogicException('Released payout allocation evidence is immutable.');
            }

            if ($conversion->getRawOriginal('affiliate_payout_id') !== null && $conversion->isDirty('affiliate_payout_id')) {
                throw new LogicException('Payout allocation can only be released by payout settlement.');
            }

            if (($conversion->getOriginal('released_payout_ids') ?? []) !== []
                && $conversion->isDirty(['affiliate_id', 'owner_type', 'owner_id', 'payer_reference', 'commission_currency', 'commission_minor', 'occurred_at', 'external_reference', 'conversion_type', 'parent_conversion_id'])) {
                throw new LogicException('Released payout allocation financial terms are immutable.');
            }

            if ($conversion->isDirty(['posting_event_key', 'posting_payload_hash', 'posting_allocation_index', 'posting_allocation_count'])) {
                throw new LogicException('Recorded posting allocation identity is immutable.');
            }

            if ($conversion->isDirty('performance_bonus_key')) {
                throw new LogicException('Performance bonus identity is immutable.');
            }

            if ($conversion->getOriginal('performance_bonus_key') !== null && ($conversion->isDirty(['affiliate_id', 'owner_type', 'owner_id', 'external_reference', 'occurred_at', 'commission_minor', 'commission_currency', 'value_minor', 'subtotal_minor'])
                || ($conversion->metadata['bonus_type'] ?? null) !== ($conversion->getOriginal('metadata')['bonus_type'] ?? null)
                || ($conversion->metadata['metrics'] ?? null) !== ($conversion->getOriginal('metadata')['metrics'] ?? null)
                || ($conversion->metadata['ranking_outcome'] ?? null) !== ($conversion->getOriginal('metadata')['ranking_outcome'] ?? null))) {
                throw new LogicException('Accepted performance bonus terms are immutable.');
            }

            if ($conversion->isDirty('verified_correction_key')) {
                throw new LogicException('Verified correction identity is immutable.');
            }

            if ($conversion->getOriginal('verified_correction_key') !== null && ($conversion->isDirty(['affiliate_id', 'parent_conversion_id', 'source_scope', 'source_ref', 'external_reference', 'event_type', 'origin', 'conversion_type', 'idempotency_key', 'owner_id', 'owner_type', 'occurred_at', 'value_minor', 'subtotal_minor', 'commission_minor', 'commission_currency'])
                || ($conversion->metadata['verified_service_correction'] ?? null) !== ($conversion->getOriginal('metadata')['verified_service_correction'] ?? null))) {
                throw new LogicException('Verified service correction terms are immutable.');
            }

            if ($conversion->getOriginal('origin') === VerifiedServicePosting::SOURCE && $conversion->getOriginal('conversion_type') === 'external') {
                if ($conversion->isDirty(['affiliate_id', 'affiliate_program_id', 'affiliate_link_id', 'source_scope', 'source_ref', 'external_reference', 'event_type', 'origin', 'conversion_type', 'idempotency_key', 'owner_id', 'owner_type', 'occurred_at', 'value_minor', 'subtotal_minor', 'commission_minor', 'commission_currency'])) {
                    throw new LogicException('Verified service posting identity and original financial terms are immutable.');
                }

                $original = $conversion->getOriginal('metadata');

                foreach (['verified_service_terms', 'verified_service_attribution', 'verified_service_provider', 'verified_service_provider_event_id', 'verified_service_schedule'] as $key) {
                    if (($conversion->metadata[$key] ?? null) !== ($original[$key] ?? null)) {
                        throw new LogicException('Verified service evidence and accepted commission schedule are immutable.');
                    }
                }
            }

            if ($conversion->isDirty('payer_reference')) {
                throw new LogicException('Conversion legal payer is immutable.');
            }

            if ($conversion->isDirty(['program_policy_version_id', 'customer_assignment_id'])) {
                throw new LogicException('Conversion accepted policy and customer assignment references are immutable.');
            }

            if ($conversion->getOriginal('program_policy_version_id') !== null && $conversion->getOriginal('mature_at') !== null
                && $conversion->isDirty('mature_at') && ! ($conversion->getOriginal('qualified_at') === null && $conversion->qualified_at !== null)) {
                throw new LogicException('Accepted conversion maturity time is immutable.');
            }

            $originalMetadata = $conversion->getOriginal('metadata') ?? [];
            $metadata = $conversion->metadata ?? [];

            if ($conversion->getOriginal('program_policy_version_id') !== null
                && ($conversion->getOriginal('channel') === 'upline' || $conversion->channel === 'upline')
                && ($conversion->isDirty(['channel', 'affiliate_id', 'affiliate_program_id', 'owner_type', 'owner_id', 'commission_currency', 'commission_minor', 'parent_conversion_id'])
                    || ($metadata['base_conversion'] ?? null) !== ($originalMetadata['base_conversion'] ?? null))) {
                throw new LogicException('Versioned upline obligation identity and financial terms are immutable.');
            }

            foreach (['inherited_source_business_key', 'inherited_source_conversion_id'] as $key) {
                if (array_key_exists($key, $originalMetadata) !== array_key_exists($key, $metadata)
                    || ($originalMetadata[$key] ?? null) !== ($metadata[$key] ?? null)) {
                    throw new LogicException('Inherited outcome source identity is immutable.');
                }
            }

            if (array_key_exists('inherited_source_conversion_id', $originalMetadata)
                && $conversion->isDirty(['affiliate_id', 'affiliate_attribution_id', 'affiliate_link_id', 'affiliate_program_id', 'owner_type', 'owner_id', 'idempotency_key', 'occurred_at'])) {
                throw new LogicException('Inherited outcome source identity is immutable.');
            }

            foreach (['native_order_commission', 'order_id', 'native_order_owner_type', 'native_order_owner_id'] as $key) {
                if ((($originalMetadata['native_order_commission'] ?? false) === true || ($metadata['native_order_commission'] ?? false) === true)
                    && ($originalMetadata[$key] ?? null) !== ($metadata[$key] ?? null)) {
                    throw new LogicException('Native order commission identity is immutable.');
                }
            }

            if ($conversion->getOriginal('qualified_at') !== null && $conversion->isDirty('qualified_at')) {
                throw new LogicException('Conversion qualification time is immutable once recorded.');
            }

            if ($conversion->isDirty(['participation_grant_id', 'accepted_external_leg_id']) || ($conversion->accepted_external_leg_id !== null && $conversion->isDirty(['affiliate_id', 'affiliate_program_id', 'affiliate_link_id', 'affiliate_promotion_code_id', 'source_scope', 'source_ref', 'external_reference', 'event_type', 'origin', 'idempotency_key', 'owner_id', 'owner_type', 'occurred_at']))) {
                throw new LogicException('Accepted external participation identity is immutable.');
            }
        });

        static::deleting(function (self $conversion): void {
            if ($conversion->posting_event_key !== null) {
                throw new LogicException('Recorded commercial posting allocations cannot be deleted.');
            }

            if ($conversion->affiliate_payout_id !== null || ($conversion->released_payout_ids ?? []) !== []) {
                throw new LogicException('Payout allocation evidence cannot be deleted.');
            }

            if ($conversion->performance_bonus_key !== null) {
                throw new LogicException('Accepted performance bonus records require financial correction, not deletion.');
            }
        });

        static::creating(function (self $conversion): void {
            self::stampConversionRate($conversion);
        });

        static::saving(function (self $conversion): void {
            if (! $conversion->exists) {
                self::assignOwner($conversion);
                $conversion->payer_reference = self::resolvePayer($conversion);
            }

            if (! $conversion->isDirty(['affiliate_payout_id', 'affiliate_id', 'commission_currency', 'payer_reference'])
                || $conversion->affiliate_payout_id === null) {
                return;
            }

            app(PayoutAccountingReader::class)->assertConversionLink(
                $conversion->affiliate_payout_id,
                (string) $conversion->getKey(),
                $conversion->exists ? (string) $conversion->getKey() : null,
                $conversion->affiliate_id,
                $conversion->commission_currency,
                $conversion->payer_reference,
                spl_object_id($conversion->getConnection()),
            );
        });

        static::saving(function (self $conversion): void {
            if (! $conversion->exists && ! $conversion->skipAutoApproval && $conversion->conversion_type !== 'adjustment' && config('affiliates.commissions.auto_approve', false)
                && $conversion->status->equals(PendingConversion::class)
                && app(ConversionPolicyGate::class)
                    ->approvalBlockReason($conversion, CarbonImmutable::now()) === null) {
                $conversion->status = new ApprovedConversion($conversion);
            }

            if ($conversion->exists && ! $conversion->isDirty('status')) {
                return;
            }

            $status = self::resolveStatus($conversion);

            if ($status->equals(ApprovedConversion::class) || $status->equals(PaidConversion::class)) {
                $reason = app(ConversionPolicyGate::class)->payoutBlockReason($conversion, CarbonImmutable::now());
                $recordingHeldAdjustment = $conversion->conversion_type === 'adjustment' && ! $conversion->exists
                    && $status->equals(ApprovedConversion::class) && is_string($reason) && str_starts_with($reason, 'maturity hold:');

                if ($reason !== null && ! $recordingHeldAdjustment) {
                    throw new LogicException('Conversion approval blocked by accepted policy: ' . $reason);
                }
            }

            if ($status->equals(ApprovedConversion::class)) {
                $conversion->approved_at ??= CarbonImmutable::now();
                $conversion->rejected_at = null;
            } elseif ($status->equals(RejectedConversion::class)) {
                $conversion->rejected_at ??= CarbonImmutable::now();
            } elseif ($status->equals(PaidConversion::class)) {
                $conversion->paid_at ??= CarbonImmutable::now();
            } elseif ($status->equals(ReversedConversion::class)) {
                $conversion->reversed_at ??= CarbonImmutable::now();
            }

        });
    }

    /**
     * @return Attribute<string|null, string|null>
     */
    protected function externalReference(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->attributes['external_reference'] ?? null,
            set: fn (?string $value): ?string => $value,
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'released_payout_ids' => 'array',
            'posting_allocation_index' => 'integer',
            'posting_allocation_count' => 'integer',
            'commission_override' => 'array',
            'upline_levels' => 'array',
            'occurred_at' => 'immutable_datetime',
            'qualified_at' => 'immutable_datetime',
            'mature_at' => 'immutable_datetime',
            'budget_requested_minor' => 'integer',
            'budget_requested_count' => 'integer',
            'budget_reserved_minor' => 'integer',
            'budget_reserved_count' => 'integer',
            'budget_committed_minor' => 'integer',
            'budget_committed_count' => 'integer',
            'approved_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'reversed_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'value_minor' => 'integer',
            'held_minor' => 'integer',
            'commission_rate_to_base' => 'decimal:8',
            'status' => ConversionStatus::class,
        ];
    }

    /**
     * Commission in the stamped base currency, or null when unconvertible.
     *
     * The stored rate wins so history never shifts; otherwise the rate
     * effective at occurred_at is used. Reporting only: never money movement.
     */
    public function baseCommissionMinor(): ?int
    {
        $minor = (int) ($this->commission_minor ?? 0);
        $currency = mb_strtoupper((string) ($this->commission_currency ?? ''));

        if ($this->commission_rate_to_base !== null) {
            if ($this->commission_rate_base === null || mb_trim($this->commission_rate_base) === '') {
                return null;
            }

            $base = MoneyFormatter::normalizeCurrency($this->commission_rate_base);

            if (MoneyFormatter::normalizeCurrency($currency) === $base) {
                return $minor;
            }

            return CurrencyMinorMath::convert($minor, $currency, $base, $this->commission_rate_to_base);
        }

        $provider = app(ExchangeRateProvider::class);
        $provider = self::snapshotProvider($provider);
        $base = $provider->baseCurrency();

        if ($currency === $base) {
            return $minor;
        }

        $occurredAt = $this->occurredAt();

        if ($occurredAt === null) {
            return null;
        }

        $rate = $provider->rate($currency, $base, $occurredAt);

        return $rate === null ? null : CurrencyConverter::convertAtRate($minor, $currency, $base, $rate);
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    public function isPaid(): bool
    {
        return $this->paid_at !== null;
    }

    private static function assignOwner(self $conversion): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return;
        }

        if ($conversion->owner_id !== null) {
            return;
        }

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->autoAssignOnCreate) {
            return;
        }

        $owner = OwnerContext::resolve();

        if ($owner) {
            $conversion->owner_type = $owner->getMorphClass();
            $conversion->owner_id = $owner->getKey();
        }
    }

    private static function resolvePayer(self $conversion): string
    {
        $parentId = match (true) {
            in_array($conversion->conversion_type, ['adjustment', 'reversal'], true) => $conversion->parent_conversion_id,
            $conversion->channel === 'upline' => $conversion->metadata['base_conversion'] ?? null,
            default => null,
        };

        if (in_array($conversion->conversion_type, ['adjustment', 'reversal'], true) || $conversion->channel === 'upline') {
            if (! is_string($parentId) || $parentId === '') {
                throw new LogicException('Derived commission requires its original payer obligation.');
            }

            $parent = self::query()->withoutOwnerScope()->findOrFail($parentId);

            if ($parent->commission_currency !== $conversion->commission_currency
                || $parent->owner_type !== $conversion->owner_type
                || (string) $parent->owner_id !== (string) $conversion->owner_id
                || (in_array($conversion->conversion_type, ['adjustment', 'reversal'], true) && $parent->affiliate_id !== $conversion->affiliate_id)) {
                throw new LogicException('Derived commission payer obligation does not match the original posting.');
            }

            $payer = PayerReference::validate($parent->payer_reference);
        } else {
            $payer = PayerReference::resolve(new CommissionPayerContext(
                (string) $conversion->affiliate_id,
                $conversion->affiliate_program_id,
                $conversion->origin,
                $conversion->source_scope,
                $conversion->external_reference,
                $conversion->conversion_type,
                (string) $conversion->commission_currency,
                $conversion->owner_type,
                $conversion->owner_id === null ? null : (string) $conversion->owner_id,
                $conversion->accepted_external_leg_id,
            ));
        }

        $supplied = $conversion->getAttribute('payer_reference');

        if ($supplied !== null && $supplied !== $payer) {
            throw new LogicException('Conversion payer conflicts with the authoritative obligation.');
        }

        return $payer;
    }

    private static function resolveStatus(self $conversion): ConversionStatus
    {
        return ConversionStatus::fromString($conversion->status, $conversion);
    }

    private static function stampConversionRate(self $conversion): void
    {
        if ($conversion->commission_rate_to_base !== null) {
            return;
        }

        $currency = mb_strtoupper((string) ($conversion->commission_currency ?? ''));

        if ($currency === '') {
            return;
        }

        $provider = app(ExchangeRateProvider::class);
        $provider = self::snapshotProvider($provider);
        $base = $provider->baseCurrency();

        if ($currency === $base) {
            $conversion->commission_rate_to_base = '1.00000000';
            $conversion->commission_rate_base = $base;

            return;
        }

        $occurredAt = $conversion->occurredAt();

        if ($occurredAt === null) {
            return;
        }

        $rate = $provider->rate($currency, $base, $occurredAt);

        if ($rate === null || ! is_finite($rate) || $rate <= 0) {
            return;
        }

        $stored = BigDecimal::of((string) $rate)->toScale(8, RoundingMode::HalfUp);

        if (! $stored->isPositive() || $stored->isGreaterThanOrEqualTo('1000000000000')) {
            return;
        }

        $conversion->commission_rate_to_base = (string) $stored;
        $conversion->commission_rate_base = $base;
    }

    private static function snapshotProvider(ExchangeRateProvider $provider): ExchangeRateProvider
    {
        return $provider instanceof ExchangeRateTableProvider ? $provider->snapshot() : $provider;
    }

    private function occurredAt(): ?CarbonInterface
    {
        $occurred = $this->getAttribute('occurred_at');

        if ($occurred instanceof CarbonInterface) {
            return $occurred;
        }

        if (is_string($occurred) && $occurred !== '') {
            return CarbonImmutable::parse($occurred);
        }

        return null;
    }
}
