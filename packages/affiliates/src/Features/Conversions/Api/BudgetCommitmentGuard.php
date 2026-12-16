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
     * @return array{commitment_id: string|null, committed_minor: int, exhausted: bool}
     */
    public function commitForConversion(?string $programId, string $affiliateId, ?string $campaignKey, string $currency, int $amountMinor, CarbonImmutable $occurredAt, array $budgetTerms): array;

    public function releaseForConversion(string $conversionId, ?int $amountMinor = null): void;
}
