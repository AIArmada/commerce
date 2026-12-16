<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use Carbon\CarbonImmutable;

interface CommissionRuleCalculation
{
    /** @param array<string, mixed> $context */
    public function quote(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null): CommissionCalculationResult;

    /** @param array<string, mixed> $context */
    public function calculate(string $affiliateId, int $orderAmountMinor, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null): CommissionCalculationResult;

    /**
     * Price order lines with line-specific rule matching while applying
     * fixed commissions, promotions and minimum/maximum bounds once per
     * event. Promotion and clamp allocation across lines is the caller's
     * responsibility via the returned event totals.
     *
     * @param  list<array{key: string, basis_minor: int, context: array<string, mixed>}>  $lines
     * @param  array<string, mixed>  $context
     */
    public function calculateLineComponents(string $affiliateId, array $lines, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null): CommissionLineCalculationResult;
}
