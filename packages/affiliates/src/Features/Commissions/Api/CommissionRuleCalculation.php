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

    /**
     * Price raw order lines: computes each line's commission basis from the
     * configured/policy line-pricing options (discount and shipping totals
     * apportioned across lines, exclusions applied), then prices each
     * eligible line with its own rule context. The returned metadata carries
     * the eligible basis, the full line calculation and an `order_lines`
     * schedule describing the accepted per-line terms.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $context
     */
    public function calculateForOrderLines(string $affiliateId, array $lines, int $orderDiscountMinor, int $orderShippingMinor, array $context = [], ?CarbonImmutable $occurredAt = null, ?ProgramParticipationScope $participation = null, bool $consumePromotions = true): CommissionLineCalculationResult;
}
