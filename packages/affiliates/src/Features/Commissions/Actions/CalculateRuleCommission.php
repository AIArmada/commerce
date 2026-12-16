<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Actions;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCalculationResult;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionSchedule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Commissions\Queries\FindCommissionRules;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationEligibility;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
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

            return $this->calculateForAffiliate($affiliate, $orderAmountMinor, $context, $consumePromotions, $occurredAt, $authorization);
        });
    }

    /** @param array<string, mixed> $context */
    private function calculateForAffiliate(AffiliateProfile $affiliate, int $orderAmountMinor, array $context, bool $consumePromotions, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): CommissionCalculationResult
    {
        $context = array_merge($context, [
            'affiliate_id' => $affiliate->reference->id,
            'order_amount_minor' => $orderAmountMinor,
        ]);

        [$defaultType, $defaultValue] = $authorization === null
            ? $this->defaultTerms($context, $occurredAt, $authorization)
            : [$authorization->terms->type, $authorization->terms->value];
        $rules = $this->withProgramConfiguration($authorization, fn () => $this->rules->matchingRules($context, $occurredAt));
        $rule = $rules->first();
        $maximum = config('affiliates.commissions.maximum_minor');
        $schedule = new CommissionSchedule(
            defaultType: $defaultType,
            defaultValue: $defaultValue,
            baseType: $rule->commission_type ?? $defaultType,
            baseValue: $rule->commission_value ?? $defaultValue,
            tierRate: $this->selectVolumeRate($affiliate, $context, $occurredAt, $authorization),
            promotions: $this->selectPromotions($affiliate, $context, $consumePromotions, $occurredAt, $authorization),
            minimum: max(0, (int) config('affiliates.commissions.minimum_minor', 0)),
            maximum: $maximum === null ? null : (int) $maximum,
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
    private function defaultTerms(array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization = null): array
    {
        $programId = $context['program_id'] ?? null;

        if ($programId === null) {
            return [CommissionType::Percentage, (int) config('affiliates.commissions.default_rate', 1000)];
        }

        if (! is_string($programId)) {
            throw new LogicException('A program ID must be a UUID string.');
        }

        $policyVersionId = $context['policy_version_id'] ?? null;
        $snapshot = $this->withProgramConfiguration(
            $authorization,
            fn () => is_string($policyVersionId) && $policyVersionId !== ''
                ? app(ProgramPolicyReader::class)->snapshotById($policyVersionId)
                : app(ProgramPolicyReader::class)->effectiveAt($programId, $occurredAt),
        );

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
    private function selectVolumeRate(AffiliateProfile $affiliate, array $context, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): ?int
    {
        $programId = $context['program_id'] ?? null;

        $reference = $affiliate->currency !== null && mb_trim($affiliate->currency) !== ''
            ? mb_strtoupper(mb_trim($affiliate->currency)) : RevenueVolume::default();
        $since = $occurredAt->startOfMonth();

        if ($programId !== null && $programId !== '') {
            if (! is_string($programId)) {
                throw new LogicException('A program ID must be a UUID string.');
            }

            $folded = app(TrackingLinkReader::class)->programVolume($affiliate->reference->id, $programId, $reference, $since, until: $occurredAt)->byCurrency;
        } else {
            $folded = [];

            foreach ($this->statistics->totals($affiliate->reference->id, $reference, spl_object_id((new AffiliateCommissionPromotion)->getConnection()), $since, $occurredAt, inclusiveUntil: true) as $row) {
                $folded[$row->currency] = $row->revenueMinor;
            }
        }

        $volumeIn = [];

        $volumeFor = function (string $currency) use ($folded, &$volumeIn, $occurredAt, $authorization): int {
            return $volumeIn[$currency] ??= $this->withProgramConfiguration($authorization, fn (): int => RevenueVolume::measurableIn($folded, $currency, $occurredAt));
        };

        $eligible = $this->withProgramConfiguration($authorization, fn () => $this->volumeTiersForProgram($programId))
            ->filter(fn (AffiliateVolumeTier $candidate): bool => $candidate->containsVolume($volumeFor($candidate->currencyCode())));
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

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{type: string, value: int}>
     */
    private function selectPromotions(AffiliateProfile $affiliate, array $context, bool $consumePromotions, CarbonImmutable $occurredAt, ?ProgramParticipationEligibility $authorization): array
    {
        $programId = $context['program_id'] ?? null;

        $promotions = $this->withProgramConfiguration($authorization, fn () => $this->promotionsForProgram($programId, $occurredAt))
            ->filter(fn (AffiliateCommissionPromotion $promo) => $promo->appliesToAffiliate($affiliate->reference->id, $occurredAt));

        $selected = [];

        foreach ($promotions as $promotion) {
            if (! $consumePromotions || $this->withProgramConfiguration($authorization, fn (): bool => $this->promotionUsage->consume((string) $promotion->getKey(), $occurredAt))) {
                $selected[] = ['type' => $promotion->bonus_type, 'value' => $promotion->bonus_value];
            }
        }

        return $selected;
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
