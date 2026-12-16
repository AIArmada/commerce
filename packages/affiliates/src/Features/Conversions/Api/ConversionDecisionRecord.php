<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversionDecision;
use Carbon\CarbonImmutable;

final readonly class ConversionDecisionRecord
{
    /**
     * @param  array<string, mixed>|null  $appliedRules
     * @param  array<string, mixed>|null  $excludedRules
     * @param  array<string, mixed>|null  $fxEvidence
     * @param  array<string, mixed>|null  $maturityEvidence
     * @param  array<string, mixed>|null  $budgetEvidence
     * @param  array<string, mixed>|null  $snapshot
     */
    public function __construct(
        public string $id,
        public string $conversionId,
        public string $affiliateId,
        public ?string $programPolicyVersionId,
        public ?string $customerAssignmentId,
        public ?string $attributionReason,
        public int $basisMinor,
        public int $commissionMinor,
        public string $currency,
        public ?array $appliedRules,
        public ?array $excludedRules,
        public ?array $fxEvidence,
        public ?array $maturityEvidence,
        public ?array $budgetEvidence,
        public ?array $snapshot,
        public string $replayHash,
        public ?CarbonImmutable $createdAt,
    ) {}

    public static function fromModel(AffiliateConversionDecision $decision): self
    {
        return new self(
            id: (string) $decision->getKey(),
            conversionId: (string) $decision->conversion_id,
            affiliateId: (string) $decision->affiliate_id,
            programPolicyVersionId: $decision->program_policy_version_id,
            customerAssignmentId: $decision->customer_assignment_id,
            attributionReason: $decision->attribution_reason,
            basisMinor: (int) $decision->basis_minor,
            commissionMinor: (int) $decision->commission_minor,
            currency: (string) $decision->currency,
            appliedRules: $decision->applied_rules,
            excludedRules: $decision->excluded_rules,
            fxEvidence: $decision->fx_evidence,
            maturityEvidence: $decision->maturity_evidence,
            budgetEvidence: $decision->budget_evidence,
            snapshot: $decision->snapshot,
            replayHash: (string) $decision->replay_hash,
            createdAt: $decision->created_at !== null ? CarbonImmutable::instance($decision->created_at) : null,
        );
    }
}
