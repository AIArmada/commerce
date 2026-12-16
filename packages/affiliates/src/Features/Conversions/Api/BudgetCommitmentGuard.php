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
     * @return array{commitment_id: string|null, committed_minor: int, committed_count: int, exhausted: bool, currency: string, rate: string|null, requested_minor: int, requested_count: int, shortfall_minor: int, shortfall_count: int}
     */
    public function commitForConversion(?string $programId, string $affiliateId, ?string $campaignKey, string $currency, int $amountMinor, CarbonImmutable $occurredAt, array $budgetTerms, ?string $policyVersionId = null, ?CarbonImmutable $policyEffectiveFrom = null, ?int $policyVersionNumber = null): array;

    public function releaseForConversion(string $conversionId, ?int $amountMinor = null): void;

    /**
     * Reconcile current monetary and count coverage against the net effective
     * liability of all effective adjustment children using frozen original
     * requested obligation, agreed budget currency and FX evidence.
     */
    public function syncAdjustmentRelease(string $conversionId, bool $forceFullRelease = false): void;
}
