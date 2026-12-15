<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Actions;

use AIArmada\Affiliates\Features\Commissions\Api\PromotionUsage;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use Carbon\CarbonImmutable;

final readonly class ConsumePromotionUsage implements PromotionUsage
{
    public function consume(string $promotionId, ?CarbonImmutable $at = null): bool
    {
        return AffiliateCommissionPromotion::query()->active($at)->whereKey($promotionId)->increment('current_uses') === 1;
    }
}
