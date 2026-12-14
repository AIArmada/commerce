<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

use Carbon\CarbonImmutable;

interface CommissionRuleCalculation
{
    /** @param array<string, mixed> $context */
    public function quote(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null): CommissionCalculationResult;

    /** @param array<string, mixed> $context */
    public function calculate(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null): CommissionCalculationResult;
}
