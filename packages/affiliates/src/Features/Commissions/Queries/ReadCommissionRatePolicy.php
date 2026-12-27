<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Queries;

use AIArmada\Affiliates\Features\Commissions\Api\CommissionRatePolicyReader;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class ReadCommissionRatePolicy implements CommissionRatePolicyReader
{
    /** @return array<string, mixed> */
    public function ratePolicyForProgram(string $programId, CarbonImmutable $at): array
    {
        $rules = AffiliateCommissionRule::query()
            ->active($at)
            ->ordered()
            ->orderBy('id')
            ->where(function (Builder $query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->get()
            ->filter(static fn (AffiliateCommissionRule $rule): bool => ! $rule->rule_type->isPerformanceBonus())
            ->map(static fn (AffiliateCommissionRule $rule): array => [
                'id' => (string) $rule->getKey(),
                'program_id' => $rule->program_id,
                'rule_type' => $rule->rule_type->value,
                'conditions' => $rule->conditions ?? [],
                'commission_type' => $rule->commission_type->value,
                'commission_value' => (int) $rule->commission_value,
                'priority' => (int) $rule->priority,
                'is_active' => (bool) $rule->is_active,
                'starts_at' => $rule->starts_at?->toIso8601String(),
                'ends_at' => $rule->ends_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $tiers = AffiliateVolumeTier::query()
            ->where(function (Builder $query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->orderBy('min_volume_minor')
            ->get()
            ->map(static fn (AffiliateVolumeTier $tier): array => [
                'id' => (string) $tier->getKey(),
                'program_id' => $tier->program_id,
                'min_volume_minor' => (int) $tier->min_volume_minor,
                'max_volume_minor' => $tier->max_volume_minor !== null ? (int) $tier->max_volume_minor : null,
                'currency' => $tier->currencyCode(),
                'commission_rate_basis_points' => (int) $tier->commission_rate_basis_points,
                'period' => $tier->period !== '' ? $tier->period : 'monthly',
            ])
            ->values()
            ->all();

        $promotions = AffiliateCommissionPromotion::query()
            ->active($at)
            ->where(function (Builder $query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->get()
            ->map(static fn (AffiliateCommissionPromotion $promotion): array => [
                'id' => (string) $promotion->getKey(),
                'program_id' => $promotion->program_id ?? null,
                'bonus_type' => $promotion->bonus_type,
                'bonus_value' => (int) $promotion->bonus_value,
                'affiliate_ids' => $promotion->affiliate_ids,
                'starts_at' => $promotion->starts_at->toIso8601String(),
                'ends_at' => $promotion->ends_at->toIso8601String(),
                'max_uses' => $promotion->max_uses !== null ? (int) $promotion->max_uses : null,
            ])
            ->values()
            ->all();

        $maximum = config('affiliates.commissions.maximum_minor');

        return [
            'rules' => $rules,
            'volume_tiers' => $tiers,
            'promotions' => $promotions,
            'minimum_minor' => max(0, (int) config('affiliates.commissions.minimum_minor', 0)),
            'maximum_minor' => $maximum === null ? null : (int) $maximum,
            'captured_at' => $at->toIso8601String(),
        ];
    }
}
