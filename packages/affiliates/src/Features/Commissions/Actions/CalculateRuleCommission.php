<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Actions;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCalculationResult;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionLineCalculationResult;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionLineSchedule;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Commissions\Queries\FindCommissionRules;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Conversions\Api\OrderLineBasisCalculation;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationEligibility;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicySnapshot;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use LogicException;

final readonly class CalculateRuleCommission implements CommissionRuleCalculation
{
    public function __construct(
        private FindCommissionRules $rules,
        private ConsumePromotionUsage $promotionUsage,
        private ConversionStatisticsReader $statistics,
        private OrderLineBasisCalculation $lineBasis,
    ) {}

    public function quote(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null): CommissionCalculationResult
    {
        return $this->evaluate($affiliateId, $orderAmountMinor, $context, false, $occurredAt ?? CarbonImmutable::now(), $participation);
    }

    public function calculate(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null): CommissionCalculationResult
    {
        return $this->evaluate($affiliateId, $orderAmountMinor, $context, true, $occurredAt ?? CarbonImmutable::now(), $participation);
    }

    /** @param array<string, mixed> $context */
    private function evaluate(
        string $affiliateId,
        int $orderAmountMinor,
        array $context,
        bool $consumePromotions,
        CarbonImmutable $occurredAt,
        ?ProgramParticipationScope $participation,
    ): CommissionCalculationResult {
        $connection = (new AffiliateCommissionPromotion)->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        if ($connection !== (new AffiliateCommissionPromotion)->getConnection()
            || $connection !== (new AffiliateCommissionRule)->getConnection()
            || $connection !== (new AffiliateVolumeTier)->getConnection()) {
            throw new LogicException('Commission calculation requires a shared database connection.');
        }

        $this->statistics->assertConnection(spl_object_id($connection));

        return $connection->transaction(function () use ($affiliateId, $orderAmountMinor, $context, $connection, $consumePromotions, $occurredAt, $participation): CommissionCalculationResult {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');

            $authorization = null;

            if ($participation !== null) {
                $programId = $context['program_id'] ?? null;

                if (! is_string($programId)) {
                    throw new LogicException('Delegated commission calculation requires an exact program ID.');
                }

                $authorization = app(ProgramParticipationReader::class)->lockEligible($affiliateId, $programId, $participation, $occurredAt, spl_object_id($connection));
            }

            if (! $affiliate->commercial) {
                return $this->zeroCommission($affiliate, $orderAmountMinor, $context, $occurredAt, $authorization);
            }

            $policySnapshot = $this->resolvePolicySnapshot($context, $occurredAt, $authorization);

            if ($consumePromotions) {
                $this->assertPolicyAccepted($affiliate, $policySnapshot, $occurredAt, $participation);
            }

            return $this->calculateForAffiliate($affiliate, $orderAmountMinor, $context, $consumePromotions, $occurredAt, $authorization, $policySnapshot);
        });
    }

    /** @param array<string, mixed> $context */
    private function calculateForAffiliate(AffiliateProfile $affiliate, int $orderAmountMinor, array $context, bool $consumePromotions, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization, ?ProgramPolicySnapshot $policySnapshot = null): CommissionCalculationResult
    {
        $context = array_merge($context, [
            'affiliate_id' => $affiliate->reference->id,
            'order_amount_minor' => $orderAmountMinor,
        ]);

        [$defaultType, $defaultValue] = $authorization === null
            ? $this->defaultTerms($context, $occurredAt, $policySnapshot)
            : [$authorization->terms->type, $authorization->terms->value];
        $frozen = $this->frozenRatePolicy($context, $authorization, $policySnapshot);
        $rules = $frozen !== null
            ? $this->matchingFrozenRules($frozen, $context, $occurredAt)
            : $this->withProgramConfiguration($authorization, fn () => $this->rules->matchingRules($context, $occurredAt));
        $rule = $rules->first();
        $configuredMaximum = config('affiliates.commissions.maximum_minor');
        $maximum = $frozen !== null
            ? ($frozen['maximum_minor'] ?? null)
            : ($configuredMaximum === null ? null : (int) $configuredMaximum);
        $schedule = new CommissionSchedule(
            defaultType: $defaultType,
            defaultValue: $defaultValue,
            baseType: $rule->commission_type ?? $defaultType,
            baseValue: $rule->commission_value ?? $defaultValue,
            tierRate: $frozen !== null
                ? $this->tierRateFromTiers($affiliate, $context, $occurredAt, $authorization, $this->frozenTierModels($frozen))
                : $this->selectVolumeRate($affiliate, $context, $occurredAt, $authorization),
            promotions: $this->selectPromotions($affiliate, $context, $consumePromotions, $occurredAt, $authorization, $frozen !== null ? $this->frozenPromotionModels($frozen) : null, $frozen !== null),
            minimum: $frozen !== null ? (int) ($frozen['minimum_minor'] ?? 0) : max(0, (int) config('affiliates.commissions.minimum_minor', 0)),
            maximum: $maximum === null ? null : (int) $maximum,
            policyVersionId: $policySnapshot?->id,
            ratePolicyFrozen: $frozen !== null,
            ratePolicyCapturedAt: isset($frozen['captured_at']) && is_string($frozen['captured_at']) ? $frozen['captured_at'] : null,
        );
        $amounts = $schedule->evaluate($orderAmountMinor);

        return new CommissionCalculationResult(
            baseCommissionMinor: $amounts['base'],
            volumeBonusMinor: $amounts['volume'],
            promotionBonusMinor: $amounts['promotion'],
            finalCommissionMinor: $amounts['final'],
            appliedRules: $rules->pluck('id')->all(),
            metadata: [
                'order_amount_minor' => $orderAmountMinor,
                'occurred_at' => $occurredAt->toIso8601String(),
                'context' => $context,
                'schedule' => $schedule->toArray(),
                'policy_version_id' => $policySnapshot?->id,
                'rate_policy_frozen' => $frozen !== null,
                'rate_policy_captured_at' => $frozen['captured_at'] ?? null,
                'participation_grant_id' => $authorization?->grantId,
            ]
        );
    }

    /**
     * @return Collection<int, AffiliateVolumeTier>
     */
    private function volumeTiersForProgram(mixed $programId): Collection
    {
        return AffiliateVolumeTier::query()
            ->when(
                $programId,
                fn (Builder $query) => $query->where(function (Builder $inner) use ($programId): void {
                    $inner->whereNull('program_id')->orWhere('program_id', $programId);
                }),
                fn (Builder $query) => $query->whereNull('program_id')
            )
            ->orderBy('min_volume_minor')
            ->get();
    }

    /**
     * @return Collection<int, AffiliateCommissionPromotion>
     */
    private function promotionsForProgram(mixed $programId, CarbonImmutable $occurredAt): Collection
    {
        return AffiliateCommissionPromotion::query()
            ->active($occurredAt)
            ->when(
                $programId,
                fn (Builder $query) => $query->where(function (Builder $inner) use ($programId): void {
                    $inner->whereNull('program_id')->orWhere('program_id', $programId);
                }),
                fn (Builder $query) => $query->whereNull('program_id')
            )
            ->get();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{CommissionType, int}
     */
    private function defaultTerms(array $context, CarbonImmutable $occurredAt, ?ProgramPolicySnapshot $snapshot): array
    {
        $programId = $context['program_id'] ?? null;

        if ($programId === null) {
            return [CommissionType::Percentage, (int) config('affiliates.commissions.default_rate', 1000)];
        }

        if (! is_string($programId)) {
            throw new LogicException('A program ID must be a UUID string.');
        }

        if ($snapshot !== null) {
            return [$snapshot->commissionType, $snapshot->commissionValue];
        }

        $terms = app(ProgramReferenceReader::class)->commissionTerms(
            $programId,
            spl_object_id((new AffiliateCommissionPromotion)->getConnection()),
            $occurredAt,
        );

        return [$terms->type, $terms->value];
    }

    /** @param array<string, mixed> $context */
    private function resolvePolicySnapshot(array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): ?ProgramPolicySnapshot
    {
        $programId = $context['program_id'] ?? null;

        if (! is_string($programId) || $programId === '') {
            return null;
        }

        return $this->policySnapshot($programId, $context, $occurredAt, $authorization);
    }

    /** @param array<string, mixed> $context */
    private function policySnapshot(string $programId, array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): ?ProgramPolicySnapshot
    {
        $policyVersionId = $context['policy_version_id'] ?? null;

        if (array_key_exists('policy_version_id', $context) && $policyVersionId !== null
            && (! is_string($policyVersionId) || mb_trim($policyVersionId) === '')) {
            throw new LogicException('A program policy version ID must be a non-empty UUID string.');
        }

        if ($policyVersionId === null) {
            return $this->withProgramConfiguration(
                $authorization,
                fn (): ?ProgramPolicySnapshot => app(ProgramPolicyReader::class)->effectiveAt($programId, $occurredAt),
            );
        }

        $snapshot = $this->withProgramConfiguration(
            $authorization,
            fn (): ?ProgramPolicySnapshot => app(ProgramPolicyReader::class)->snapshotById($policyVersionId),
        );

        if ($snapshot === null || $snapshot->programId !== $programId
            || $snapshot->publishedAt === null
            || ($snapshot->effectiveFrom !== null && $snapshot->effectiveFrom->greaterThan($occurredAt))
            || ($snapshot->effectiveUntil !== null && ! $snapshot->effectiveUntil->greaterThan($occurredAt))) {
            throw new LogicException("Program policy version [{$policyVersionId}] is not an effective published version for program [{$programId}].");
        }

        return $snapshot;
    }

    private function assertPolicyAccepted(AffiliateProfile $affiliate, ?ProgramPolicySnapshot $snapshot, CarbonImmutable $occurredAt, ?ProgramParticipationScope $participation = null): void
    {
        if (! $affiliate->commercial || $snapshot === null || ! $snapshot->requiresAcceptance()) {
            return;
        }

        if (! app(ProgramPolicyReader::class)->hasAccepted($affiliate->reference->id, $snapshot->id, $occurredAt, $participation)) {
            throw new ProgramPolicyAcceptanceRequired($snapshot->id, $affiliate->reference->id);
        }
    }

    /** @param array<string, mixed> $context */
    private function selectVolumeRate(AffiliateProfile $affiliate, array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): ?int
    {
        $programId = $context['program_id'] ?? null;

        $tiers = $this->withProgramConfiguration($authorization, fn () => $this->volumeTiersForProgram($programId));

        return $this->tierRateFromTiers($affiliate, $context, $occurredAt, $authorization, $tiers);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  Collection<int, AffiliateVolumeTier>  $tiers
     */
    private function tierRateFromTiers(AffiliateProfile $affiliate, array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization, Collection $tiers): ?int
    {
        if ($tiers->isEmpty()) {
            return null;
        }

        $programId = $context['program_id'] ?? null;

        if ($programId !== null && $programId !== '' && ! is_string($programId)) {
            throw new LogicException('A program ID must be a UUID string.');
        }

        $reference = $affiliate->currency !== null && mb_trim($affiliate->currency) !== ''
            ? mb_strtoupper(mb_trim($affiliate->currency)) : RevenueVolume::default();
        $foldedByPeriod = [];

        foreach ($tiers as $candidate) {
            $period = self::tierPeriod($candidate->getAttribute('period'));

            if (array_key_exists($period, $foldedByPeriod)) {
                continue;
            }

            $since = match ($period) {
                'weekly' => $occurredAt->startOfWeek(),
                'quarterly' => $occurredAt->startOfQuarter(),
                'yearly' => $occurredAt->startOfYear(),
                'lifetime' => null,
                default => $occurredAt->startOfMonth(),
            };

            if (is_string($programId) && $programId !== '') {
                $foldedByPeriod[$period] = app(TrackingLinkReader::class)
                    ->programVolume($affiliate->reference->id, $programId, $reference, $since, until: $occurredAt)
                    ->byCurrency;
            } else {
                $folded = [];

                foreach ($this->statistics->totals($affiliate->reference->id, $reference, spl_object_id((new AffiliateCommissionPromotion)->getConnection()), $since, $occurredAt, inclusiveUntil: true) as $row) {
                    $folded[$row->currency] = $row->revenueMinor;
                }

                $foldedByPeriod[$period] = $folded;
            }
        }

        $volumeIn = [];

        $volumeFor = function (string $period, string $currency) use ($foldedByPeriod, &$volumeIn, $occurredAt, $authorization): int {
            return $volumeIn[$period][$currency] ??= $this->withProgramConfiguration(
                $authorization,
                fn (): int => RevenueVolume::measurableIn($foldedByPeriod[$period], $currency, $occurredAt),
            );
        };

        $eligible = $tiers
            ->filter(fn (AffiliateVolumeTier $candidate): bool => $candidate->containsVolume(
                $volumeFor(self::tierPeriod($candidate->getAttribute('period')), $candidate->currencyCode()),
            ));
        $comparisonCurrency = $eligible->map(fn (AffiliateVolumeTier $candidate): string => $candidate->currencyCode())->unique()->count() === 1
            ? $eligible->first()?->currencyCode() ?? $reference
            : $reference;
        $thresholds = [];

        foreach ($eligible as $candidate) {
            $thresholds[(string) $candidate->getKey()] = $this->withProgramConfiguration($authorization, fn (): int => RevenueVolume::convert($candidate->min_volume_minor, $candidate->currencyCode(), $comparisonCurrency, $occurredAt));
        }

        $tier = $eligible->sort(static function (AffiliateVolumeTier $left, AffiliateVolumeTier $right) use ($thresholds): int {
            return [$thresholds[(string) $right->getKey()], (string) $left->getKey()]
                <=> [$thresholds[(string) $left->getKey()], (string) $right->getKey()];
        })->first();

        return $tier?->commission_rate_basis_points;
    }

    private static function tierPeriod(mixed $period): string
    {
        $normalized = is_string($period) ? mb_strtolower(mb_trim($period)) : '';

        return match ($normalized) {
            'weekly', 'monthly', 'quarterly', 'yearly', 'lifetime' => $normalized,
            default => 'monthly',
        };
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  Collection<int, AffiliateCommissionPromotion>|null  $candidates
     * @return list<array{type: string, value: int}>
     */
    private function selectPromotions(AffiliateProfile $affiliate, array $context, bool $consumePromotions, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization, ?Collection $candidates = null, bool $frozenTerms = false): array
    {
        $programId = $context['program_id'] ?? null;

        $promotions = ($candidates ?? $this->withProgramConfiguration($authorization, fn () => $this->promotionsForProgram($programId, $occurredAt)))
            ->filter(fn (AffiliateCommissionPromotion $promo) => $promo->appliesToAffiliate($affiliate->reference->id, $occurredAt));

        $selected = [];

        foreach ($promotions as $promotion) {
            if (! $consumePromotions) {
                $selected[] = ['type' => $promotion->bonus_type, 'value' => $promotion->bonus_value];

                continue;
            }

            if ($frozenTerms) {
                $promotionId = $promotion->getKey();

                if (is_string($promotionId) && $promotionId !== '') {
                    $this->withProgramConfiguration($authorization, static function () use ($promotionId): void {
                        AffiliateCommissionPromotion::query()->whereKey($promotionId)->increment('current_uses');
                    });
                }

                $selected[] = ['type' => $promotion->bonus_type, 'value' => $promotion->bonus_value];

                continue;
            }

            if ($this->withProgramConfiguration($authorization, fn (): bool => $this->promotionUsage->consume((string) $promotion->getKey(), $occurredAt))) {
                $selected[] = ['type' => $promotion->bonus_type, 'value' => $promotion->bonus_value];
            }
        }

        return $selected;
    }

    /**
     * @param  list<array{key: string, basis_minor: int, context: array<string, mixed>}>  $lines
     * @param  array<string, mixed>  $context
     */
    public function calculateLineComponents(string $affiliateId, array $lines, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null): CommissionLineCalculationResult
    {
        $occurredAt ??= CarbonImmutable::now();
        $connection = (new AffiliateCommissionPromotion)->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));
        $this->statistics->assertConnection(spl_object_id($connection));

        return $connection->transaction(function () use ($affiliateId, $lines, $context, $occurredAt, $participation, $connection): CommissionLineCalculationResult {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');

            $authorization = null;

            if ($participation !== null) {
                $programId = $context['program_id'] ?? null;

                if (! is_string($programId)) {
                    throw new LogicException('Delegated commission calculation requires an exact program ID.');
                }

                $authorization = app(ProgramParticipationReader::class)->lockEligible($affiliateId, $programId, $participation, $occurredAt, spl_object_id($connection));
            }

            if (! $affiliate->commercial || $lines === []) {
                return $this->zeroLineCalculation($affiliate, $lines, $context, $occurredAt, $authorization);
            }

            $policySnapshot = $this->resolvePolicySnapshot($context, $occurredAt, $authorization);
            $this->assertPolicyAccepted($affiliate, $policySnapshot, $occurredAt, $participation);

            return $this->lineComponentsForAffiliate($affiliate, $lines, $context, $occurredAt, $authorization, $policySnapshot);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $context
     */
    public function calculateForOrderLines(string $affiliateId, array $lines, int $orderDiscountMinor, int $orderShippingMinor, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null, bool $consumePromotions = true): CommissionLineCalculationResult
    {
        $occurredAt ??= CarbonImmutable::now();
        $connection = (new AffiliateCommissionPromotion)->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));
        $this->statistics->assertConnection(spl_object_id($connection));

        return $connection->transaction(function () use ($affiliateId, $lines, $orderDiscountMinor, $orderShippingMinor, $context, $occurredAt, $participation, $consumePromotions, $connection): CommissionLineCalculationResult {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');

            $authorization = null;

            if ($participation !== null) {
                $programId = $context['program_id'] ?? null;

                if (! is_string($programId)) {
                    throw new LogicException('Delegated commission calculation requires an exact program ID.');
                }

                $authorization = app(ProgramParticipationReader::class)->lockEligible($affiliateId, $programId, $participation, $occurredAt, spl_object_id($connection));
            }

            if (! $affiliate->commercial) {
                return $this->zeroLineCalculation($affiliate, [], $context, $occurredAt, $authorization);
            }

            $policySnapshot = $this->resolvePolicySnapshot($context, $occurredAt, $authorization);

            $configured = config('affiliates.commissions.line_pricing', []);
            $configured = is_array($configured) ? $configured : [];
            $options = $policySnapshot !== null
                ? array_merge($configured, $policySnapshot->linePricingOptions())
                : $configured;
            $calculation = $this->lineBasis->calculate($lines, max(0, $orderDiscountMinor), max(0, $orderShippingMinor), $options);

            $engineLines = [];

            foreach ($calculation['lines'] as $line) {
                if (! $line['is_eligible']) {
                    continue;
                }

                $engineLines[] = [
                    'key' => (string) $line['key'],
                    'basis_minor' => (int) $line['basis_minor'],
                    'context' => [
                        'sku' => $line['sku'] ?? null,
                        'purchasable_type' => $line['purchasable_type'] ?? null,
                        'purchasable_id' => $line['purchasable_id'] ?? null,
                        'product_id' => $line['purchasable_id'] ?? null,
                        'category' => $line['category'] ?? null,
                        'category_id' => $line['category'] ?? null,
                    ],
                ];
            }

            $evidence = [
                'eligible_basis_minor' => $calculation['eligible_basis_minor'],
                'total_basis_minor' => $calculation['total_basis_minor'],
                'order_discount_minor' => max(0, $orderDiscountMinor),
                'order_shipping_minor' => max(0, $orderShippingMinor),
                'line_calculation' => $calculation,
            ];

            if ($engineLines === []) {
                [$defaultType, $defaultValue] = $authorization === null
                    ? $this->defaultTerms($context, $occurredAt, $policySnapshot)
                    : [$authorization->terms->type, $authorization->terms->value];
                $frozen = $this->frozenRatePolicy($context, $authorization, $policySnapshot);
                $configuredMaximum = config('affiliates.commissions.maximum_minor');
                $maximum = $frozen !== null
                    ? ($frozen['maximum_minor'] ?? null)
                    : ($configuredMaximum === null ? null : (int) $configuredMaximum);
                $minimum = $frozen !== null ? (int) ($frozen['minimum_minor'] ?? 0) : max(0, (int) config('affiliates.commissions.minimum_minor', 0));
                $schedule = new CommissionLineSchedule(
                    defaultType: $defaultType,
                    defaultValue: $defaultValue,
                    tierRate: null,
                    promotions: [],
                    minimum: $minimum,
                    maximum: $maximum === null ? null : (int) $maximum,
                    lines: [],
                    policyVersionId: $policySnapshot?->id,
                    ratePolicyFrozen: $frozen !== null,
                    ratePolicyCapturedAt: isset($frozen['captured_at']) && is_string($frozen['captured_at']) ? $frozen['captured_at'] : null,
                );

                return new CommissionLineCalculationResult(
                    lines: [],
                    promotionTotalMinor: 0,
                    finalTotalMinor: $schedule->evaluate()['final'],
                    appliedRules: [],
                    metadata: array_merge($evidence, [
                        'order_amount_minor' => $calculation['eligible_basis_minor'],
                        'occurred_at' => $occurredAt->toIso8601String(),
                        'context' => $context,
                        'schedule' => $schedule->toArray(),
                        'policy_version_id' => $policySnapshot?->id,
                    ]),
                );
            }

            if ($consumePromotions) {
                $this->assertPolicyAccepted($affiliate, $policySnapshot, $occurredAt, $participation);
            }

            $components = $this->lineComponentsForAffiliate($affiliate, $engineLines, $context, $occurredAt, $authorization, $policySnapshot, $consumePromotions);

            return new CommissionLineCalculationResult(
                lines: $components->lines,
                promotionTotalMinor: $components->promotionTotalMinor,
                finalTotalMinor: $components->finalTotalMinor,
                appliedRules: $components->appliedRules,
                metadata: array_merge($components->metadata, $evidence),
            );
        });
    }

    /**
     * @param  list<array{key: string, basis_minor: int, context: array<string, mixed>}>  $lines
     * @param  array<string, mixed>  $context
     */
    private function lineComponentsForAffiliate(AffiliateProfile $affiliate, array $lines, array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization, ?ProgramPolicySnapshot $policySnapshot = null, bool $consumePromotions = true): CommissionLineCalculationResult
    {
        if (! $affiliate->commercial || $lines === []) {
            return $this->zeroLineCalculation($affiliate, $lines, $context, $occurredAt, $authorization);
        }

        $totalBasis = 0;

        foreach ($lines as $line) {
            $totalBasis += max(0, (int) $line['basis_minor']);
        }

        $context = array_merge($context, [
            'affiliate_id' => $affiliate->reference->id,
            'order_amount_minor' => $totalBasis,
        ]);

        [$defaultType, $defaultValue] = $authorization === null
            ? $this->defaultTerms($context, $occurredAt, $policySnapshot)
            : [$authorization->terms->type, $authorization->terms->value];
        $frozen = $this->frozenRatePolicy($context, $authorization, $policySnapshot);
        $tierRate = $frozen !== null
            ? $this->tierRateFromTiers($affiliate, $context, $occurredAt, $authorization, $this->frozenTierModels($frozen))
            : $this->selectVolumeRate($affiliate, $context, $occurredAt, $authorization);
        $promotions = $this->selectPromotions($affiliate, $context, $consumePromotions, $occurredAt, $authorization, $frozen !== null ? $this->frozenPromotionModels($frozen) : null, $frozen !== null);

        $terms = [];
        $appliedRules = [];
        $ruleCache = [];

        $rulesFor = function (array $lineContext) use (&$ruleCache, $frozen, $authorization, $occurredAt): Collection {
            if ($frozen !== null) {
                return $this->matchingFrozenRules($frozen, $lineContext, $occurredAt);
            }

            $programId = $lineContext['program_id'] ?? null;
            $cacheKey = serialize($programId);
            $active = $ruleCache[$cacheKey] ??= $this->withProgramConfiguration(
                $authorization,
                fn (): Collection => $this->rules->rulesForProgram($programId, $occurredAt),
            );

            return $active->filter(static fn (AffiliateCommissionRule $rule): bool => $rule->matches($lineContext, $occurredAt))->values();
        };

        foreach ($lines as $line) {
            $basis = max(0, (int) $line['basis_minor']);
            $lineContext = array_merge($context, $line['context']);
            $rules = $rulesFor($lineContext);
            $rule = $rules->first();
            $ruleId = $rule !== null ? (string) $rule->getKey() : null;

            if ($ruleId !== null && ! in_array($ruleId, $appliedRules, true)) {
                $appliedRules[] = $ruleId;
            }

            $terms[] = [
                'key' => (string) $line['key'],
                'basis_minor' => $basis,
                'type' => $rule->commission_type ?? $defaultType,
                'value' => $rule->commission_value ?? $defaultValue,
                'rule_id' => $ruleId,
            ];
        }

        $configuredMaximum = config('affiliates.commissions.maximum_minor');
        $maximum = $frozen !== null
            ? ($frozen['maximum_minor'] ?? null)
            : ($configuredMaximum === null ? null : (int) $configuredMaximum);
        $minimum = $frozen !== null ? (int) ($frozen['minimum_minor'] ?? 0) : max(0, (int) config('affiliates.commissions.minimum_minor', 0));
        $schedule = new CommissionLineSchedule(
            defaultType: $defaultType,
            defaultValue: $defaultValue,
            tierRate: $tierRate,
            promotions: $promotions,
            minimum: $minimum,
            maximum: $maximum === null ? null : (int) $maximum,
            lines: $terms,
            policyVersionId: $policySnapshot?->id,
            ratePolicyFrozen: $frozen !== null,
            ratePolicyCapturedAt: isset($frozen['captured_at']) && is_string($frozen['captured_at']) ? $frozen['captured_at'] : null,
        );
        $evaluation = $schedule->evaluate();

        return new CommissionLineCalculationResult(
            lines: $evaluation['lines'],
            promotionTotalMinor: $evaluation['promotion'],
            finalTotalMinor: $evaluation['final'],
            appliedRules: $appliedRules,
            metadata: [
                'order_amount_minor' => $totalBasis,
                'occurred_at' => $occurredAt->toIso8601String(),
                'context' => $context,
                'default_type' => $defaultType->value,
                'default_value' => $defaultValue,
                'tier_rate' => $tierRate,
                'promotions' => $promotions,
                'minimum_minor' => $minimum,
                'maximum_minor' => $maximum === null ? null : (int) $maximum,
                'fixed_applied_rule_ids' => $evaluation['fixed_applied_rule_ids'],
                'schedule' => $schedule->toArray(),
                'policy_version_id' => $policySnapshot?->id,
                'rate_policy_frozen' => $frozen !== null,
                'rate_policy_captured_at' => $frozen['captured_at'] ?? null,
                'participation_grant_id' => $authorization?->grantId,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function frozenRatePolicy(array $context, ?ProgramParticipationEligibility $authorization, ?ProgramPolicySnapshot $snapshot): ?array
    {
        if ($authorization !== null) {
            return null;
        }

        $ratePolicy = $snapshot?->termsSnapshot['rate_policy'] ?? null;

        if (! is_array($ratePolicy)
            || ! is_array($ratePolicy['rules'] ?? null)
            || ! is_array($ratePolicy['volume_tiers'] ?? null)
            || ! is_array($ratePolicy['promotions'] ?? null)) {
            return null;
        }

        return $ratePolicy;
    }

    /**
     * @param  array<string, mixed>  $frozen
     * @param  array<string, mixed>  $context
     * @return Collection<int, AffiliateCommissionRule>
     */
    private function matchingFrozenRules(array $frozen, array $context, CarbonImmutable $occurredAt): Collection
    {
        return $this->frozenRuleModels($frozen)
            ->filter(static fn (AffiliateCommissionRule $rule): bool => $rule->matches($context, $occurredAt))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $frozen
     * @return Collection<int, AffiliateCommissionRule>
     */
    private function frozenRuleModels(array $frozen): Collection
    {
        $models = collect();

        foreach (is_array($frozen['rules'] ?? null) ? $frozen['rules'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $rule = new AffiliateCommissionRule;
            $rule->forceFill([
                'id' => is_string($row['id'] ?? null) ? $row['id'] : null,
                'program_id' => $row['program_id'] ?? null,
                'rule_type' => $row['rule_type'] ?? null,
                'conditions' => is_array($row['conditions'] ?? null) ? $row['conditions'] : [],
                'commission_type' => $row['commission_type'] ?? null,
                'commission_value' => isset($row['commission_value']) && is_numeric($row['commission_value']) ? (int) $row['commission_value'] : 0,
                'priority' => isset($row['priority']) && is_numeric($row['priority']) ? (int) $row['priority'] : 0,
                'is_active' => (bool) ($row['is_active'] ?? true),
                'starts_at' => is_string($row['starts_at'] ?? null) ? CarbonImmutable::parse($row['starts_at']) : null,
                'ends_at' => is_string($row['ends_at'] ?? null) ? CarbonImmutable::parse($row['ends_at']) : null,
            ]);
            $models->push($rule);
        }

        return $models;
    }

    /**
     * @param  array<string, mixed>  $frozen
     * @return Collection<int, AffiliateVolumeTier>
     */
    private function frozenTierModels(array $frozen): Collection
    {
        $models = collect();

        foreach (is_array($frozen['volume_tiers'] ?? null) ? $frozen['volume_tiers'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $tier = new AffiliateVolumeTier;
            $tier->forceFill([
                'id' => is_string($row['id'] ?? null) ? $row['id'] : null,
                'program_id' => $row['program_id'] ?? null,
                'min_volume_minor' => isset($row['min_volume_minor']) && is_numeric($row['min_volume_minor']) ? (int) $row['min_volume_minor'] : 0,
                'max_volume_minor' => isset($row['max_volume_minor']) && is_numeric($row['max_volume_minor']) ? (int) $row['max_volume_minor'] : null,
                'currency' => is_string($row['currency'] ?? null) ? $row['currency'] : null,
                'commission_rate_basis_points' => isset($row['commission_rate_basis_points']) && is_numeric($row['commission_rate_basis_points']) ? (int) $row['commission_rate_basis_points'] : 0,
                'period' => is_string($row['period'] ?? null) ? $row['period'] : 'monthly',
            ]);
            $models->push($tier);
        }

        return $models;
    }

    /**
     * @param  array<string, mixed>  $frozen
     * @return Collection<int, AffiliateCommissionPromotion>
     */
    private function frozenPromotionModels(array $frozen): Collection
    {
        $models = collect();

        foreach (is_array($frozen['promotions'] ?? null) ? $frozen['promotions'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $promotion = new AffiliateCommissionPromotion;
            $promotion->forceFill([
                'id' => is_string($row['id'] ?? null) ? $row['id'] : null,
                'program_id' => $row['program_id'] ?? null,
                'bonus_type' => is_string($row['bonus_type'] ?? null) ? $row['bonus_type'] : 'flat',
                'bonus_value' => isset($row['bonus_value']) && is_numeric($row['bonus_value']) ? (int) $row['bonus_value'] : 0,
                'affiliate_ids' => is_array($row['affiliate_ids'] ?? null) ? $row['affiliate_ids'] : null,
                'starts_at' => is_string($row['starts_at'] ?? null) ? CarbonImmutable::parse($row['starts_at']) : CarbonImmutable::now()->subYear(),
                'ends_at' => is_string($row['ends_at'] ?? null) ? CarbonImmutable::parse($row['ends_at']) : CarbonImmutable::now()->addYear(),
                'max_uses' => isset($row['max_uses']) && is_numeric($row['max_uses']) ? (int) $row['max_uses'] : null,
                'current_uses' => 0,
            ]);
            $models->push($promotion);
        }

        return $models;
    }

    /** @param  array<string, mixed>  $context */
    private function zeroCommission(AffiliateProfile $affiliate, int $orderAmountMinor, array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): CommissionCalculationResult
    {
        return new CommissionCalculationResult(
            baseCommissionMinor: 0,
            volumeBonusMinor: 0,
            promotionBonusMinor: 0,
            finalCommissionMinor: 0,
            appliedRules: [],
            metadata: [
                'order_amount_minor' => $orderAmountMinor,
                'occurred_at' => $occurredAt->toIso8601String(),
                'context' => array_merge($context, [
                    'affiliate_id' => $affiliate->reference->id,
                    'order_amount_minor' => $orderAmountMinor,
                ]),
                'non_commercial' => true,
                'participation_grant_id' => $authorization?->grantId,
            ],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $context
     */
    private function zeroLineCalculation(AffiliateProfile $affiliate, array $lines, array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): CommissionLineCalculationResult
    {
        $totalBasis = 0;

        foreach ($lines as $line) {
            $totalBasis += max(0, (int) ($line['basis_minor'] ?? 0));
        }

        return new CommissionLineCalculationResult(
            lines: [],
            promotionTotalMinor: 0,
            finalTotalMinor: 0,
            appliedRules: [],
            metadata: [
                'order_amount_minor' => $totalBasis,
                'occurred_at' => $occurredAt->toIso8601String(),
                'context' => array_merge($context, [
                    'affiliate_id' => $affiliate->reference->id,
                    'order_amount_minor' => $totalBasis,
                ]),
                'non_commercial' => ! $affiliate->commercial,
                'participation_grant_id' => $authorization?->grantId,
            ],
        );
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    private function withProgramConfiguration(?ProgramParticipationEligibility $authorization, Closure $operation): mixed
    {
        if ($authorization === null) {
            return $operation();
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($authorization->programOwnerType, $authorization->programOwnerId);

        return OwnerContext::withOwner($owner, $operation);
    }
}
