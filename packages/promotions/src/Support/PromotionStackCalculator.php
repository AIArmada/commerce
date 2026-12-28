<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Support;

use AIArmada\Promotions\Models\Promotion;
use Illuminate\Support\Collection;

final class PromotionStackCalculator
{
    /**
     * @param  Collection<int, Promotion>  $promotions
     * @return array{discount: int, applied: Collection<int, array{promotion: Promotion, discount: int}>}
     */
    public static function calculate(Collection $promotions, int $subtotalInCents): array
    {
        $appliedPromotions = collect();
        $totalDiscount = 0;
        $remainingAmount = $subtotalInCents;
        $hasAppliedNonStackable = false;

        foreach ($promotions as $promotion) {
            if ($appliedPromotions->isNotEmpty() && (! $promotion->is_stackable || $hasAppliedNonStackable)) {
                continue;
            }

            $discount = $promotion->calculateDiscount($remainingAmount);

            if ($discount > 0) {
                $totalDiscount += $discount;
                $remainingAmount -= $discount;
                $appliedPromotions->push([
                    'promotion' => $promotion,
                    'discount' => $discount,
                ]);

                if (! $promotion->is_stackable) {
                    $hasAppliedNonStackable = true;
                }
            }
        }

        return [
            'discount' => min($totalDiscount, $subtotalInCents),
            'applied' => $appliedPromotions,
        ];
    }
}
