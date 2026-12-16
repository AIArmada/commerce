<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use Carbon\CarbonImmutable;

interface BudgetCommitmentGuard
{
    /**
     * Commit commission liability against every configured budget scope.
     *
     * @param  array<string, mixed>  $budgetTerms  snapshot budgets terms
     * @return array{commitment_id: string|null, committed_minor: int, committed_count: int, exhausted: bool, currency: string, requested_minor: int, shortfall_minor: int}
     */
    public function commitForConversion(?string $programId, string $affiliateId, ?string $campaignKey, string $currency, int $amountMinor, CarbonImmutable $occurredAt, array $budgetTerms, ?string $policyVersionId = null, ?CarbonImmutable $policyEffectiveFrom = null, ?int $policyVersionNumber = null): array;

    public function releaseForConversion(string $conversionId, ?int $amountMinor = null): void;

    /**
     * Release the cumulative budget liability implied by all effective
     * adjustment children against the conversion's frozen original reservation.
     */
    public function syncAdjustmentRelease(string $conversionId, bool $forceFullRelease = false): void;
}
