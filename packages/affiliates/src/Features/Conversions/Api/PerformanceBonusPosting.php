<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface PerformanceBonusPosting
{
    /** @param array<array-key, array{bonus_type: string, affiliate_id: string, affiliate_name?: string, amount_minor: int, currency: string, reason: string, metrics: array<string, mixed>}> $bonuses */
    public function award(array $bonuses): int;
}
