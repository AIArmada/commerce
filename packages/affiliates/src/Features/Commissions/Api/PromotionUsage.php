<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

use Carbon\CarbonImmutable;

interface PromotionUsage
{
    public function consume(string $promotionId, ?CarbonImmutable $at = null): bool;
}
