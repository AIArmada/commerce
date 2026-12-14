<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Actions;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCalculationResult;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Commissions\Queries\FindCommissionRules;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use LogicException;

final readonly class CalculateRuleCommission implements CommissionRuleCalculation
{
    public function __construct(
        private FindCommissionRules $rules,
        private CommissionPricing $pricing,
        private ConsumePromotionUsage $promotionUsage,
        private ConversionStatisticsReader $statistics,
    ) {}

    public function quote(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null): CommissionCalculationResult
    {
        return $this->evaluate($affiliateId, $orderAmountMinor, $context, false, $occurredAt ?? CarbonImmutable::now());
    }

    public function calculate(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null): CommissionCalculationResult
    {
        return $this->evaluate($affiliateId, $orderAmountMinor, $context, true, $occurredAt ?? CarbonImmutable::now());
    }

    /** @param array<string, mixed> $context */
    private function evaluate(
        string $affiliateId,
        int $orderAmountMinor,
        array $context,
        bool $consumePromotions,
        CarbonImmutable $occurredAt,
    ): CommissionCalculationResult {
        $connection = (new AffiliateCommissionPromotion)->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        if ($connection !== (new AffiliateCommissionPromotion)->getConnection()
            || $connection !== (new AffiliateCommissionRule)->getConnection()
            || $connection !== (new AffiliateVolumeTier)->getConnection()) {
            throw new LogicException('Commission calculation requires a shared database connection.');
        }

        $this->statistics->assertConnection(spl_object_id($connection));

        return $connection->transaction(function () use ($affiliateId, $orderAmountMinor, $context, $connection, $consumePromotions, $occurredAt): CommissionCalculationResult {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');

            return $this->calculateForAffiliate($affiliate, $orderAmountMinor, $context, $consumePromotions, $occurredAt);
        });
    }

    /** @param array<string, mixed> $context */
    private function calculateForAffiliate(AffiliateProfile $affiliate, int $orderAmountMinor, array $context, bool $consumePromotions, CarbonImmutable $occurredAt): CommissionCalculationResult
    {
        $context = array_merge($context, [
            'affiliate_id' => $affiliate->reference->id,
            'order_amount_minor' => $orderAmountMinor,
        ]);

        $defaultCommission = $this->defaultCommission($orderAmountMinor, $context);
        $rules = $this->rules->matchingRules($context, $occurredAt);

        $baseCommission = $rules->first()?->calculateCommission($orderAmountMinor) ?? $defaultCommission;

        $volumeBonus = $this->calculateVolumeBonus($affiliate, $orderAmountMinor, $context, $defaultCommission, $occurredAt);

        $promotionBonus = $this->calculatePromotionBonus($affiliate, $baseCommission, $context, $consumePromotions, $occurredAt);

        $finalCommission = $this->pricing->clamp($baseCommission + $volumeBonus + $promotionBonus);

        return new CommissionCalculationResult(
            baseCommissionMinor: $baseCommission,
            volumeBonusMinor: $volumeBonus,
            promotionBonusMinor: $promotionBonus,
            finalCommissionMinor: $finalCommission,
            appliedRules: $rules->pluck('id')->all(),
            metadata: [
                'order_amount_minor' => $orderAmountMinor,
                'occurred_at' => $occurredAt->toIso8601String(),
                'context' => $context,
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

    /** @param array<string, mixed> $context */
    private function defaultCommission(int $orderAmountMinor, array $context): int
    {
        $programId = $context['program_id'] ?? null;

        if ($programId === null) {
            return (int) round($orderAmountMinor * (int) config('affiliates.commissions.default_rate', 1000) / 10000);
        }

        if (! is_string($programId)) {
            throw new LogicException('A program ID must be a UUID string.');
        }

        $terms = app(ProgramReferenceReader::class)->commissionTerms(
            $programId,
            spl_object_id((new AffiliateCommissionPromotion)->getConnection())
        );

        return match ($terms->type) {
            CommissionType::Percentage => (int) round($orderAmountMinor * $terms->value / 10000),
            CommissionType::Fixed => $terms->value,
        };
    }

    /** @param array<string, mixed> $context */
    private function calculateVolumeBonus(AffiliateProfile $affiliate, int $orderAmountMinor, array $context, int $defaultCommission, CarbonImmutable $occurredAt): int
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

        $volumeFor = function (string $currency) use ($folded, &$volumeIn): int {
            return $volumeIn[$currency] ??= RevenueVolume::measurableIn($folded, $currency);
        };

        $tier = $this->volumeTiersForProgram($programId)
            ->filter(fn (AffiliateVolumeTier $candidate): bool => $candidate->containsVolume($volumeFor($candidate->currencyCode())))
            ->sort(function (AffiliateVolumeTier $left, AffiliateVolumeTier $right) use ($reference): int {
                $converter = app(CurrencyConverter::class);
                $leftMin = $converter->convertMinor($left->min_volume_minor, $left->currencyCode(), $reference);
                $rightMin = $converter->convertMinor($right->min_volume_minor, $right->currencyCode(), $reference);

                if ($leftMin === null && $rightMin === null) {
                    return 0;
                }

                if ($leftMin === null) {
                    return 1;
                }

                if ($rightMin === null) {
                    return -1;
                }

                return $rightMin <=> $leftMin;
            })
            ->first();

        if (! $tier) {
            return 0;
        }

        $tierCommission = (int) round($orderAmountMinor * $tier->commission_rate_basis_points / 10000);

        return max(0, $tierCommission - $defaultCommission);
    }

    /** @param array<string, mixed> $context */
    private function calculatePromotionBonus(AffiliateProfile $affiliate, int $baseCommission, array $context, bool $consumePromotions, CarbonImmutable $occurredAt): int
    {
        $programId = $context['program_id'] ?? null;

        $promotions = $this->promotionsForProgram($programId, $occurredAt)
            ->filter(fn (AffiliateCommissionPromotion $promo) => $promo->appliesToAffiliate($affiliate->reference->id, $occurredAt));

        $totalBonus = 0;

        foreach ($promotions as $promotion) {
            if (! $consumePromotions || $this->promotionUsage->consume((string) $promotion->getKey(), $occurredAt)) {
                $totalBonus += $promotion->calculateBonus($baseCommission);
            }
        }

        return $totalBonus;
    }
}
