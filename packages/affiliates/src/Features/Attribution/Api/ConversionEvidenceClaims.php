<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface ConversionEvidenceClaims
{
    public function submit(string $scopeReference, string $externalReference, string $eventType, int $reportedMinor, string $currency, string $evidenceReference, string $submissionReference, CarbonImmutable $responseDeadline): ConversionEvidenceClaimRecord;

    public function read(string $scopeReference, string $claimId): ConversionEvidenceClaimRecord;

    public function transition(string $scopeReference, string $claimId, ConversionEvidenceClaimAction $action, string $actionReference, int $expectedVersion, ?string $evidenceReference = null, ?string $reasonCode = null, ?CarbonImmutable $appealDeadline = null): ConversionEvidenceClaimRecord;

    /** @return list<ConversionEvidenceClaimRecord> */
    public function listOwn(string $scopeReference, ?string $afterId = null, int $limit = 50): array;

    /** @return list<ConversionEvidenceClaimRecord> */
    public function listForScope(string $scopeReference, ?string $afterId = null, int $limit = 50): array;

    /** @return list<ConversionEvidenceClaimRecord> */
    public function history(string $scopeReference, string $claimId): array;

    /**
     * Current-owner corroborated evidence matching the exact event, currency,
     * verified amount, claimant and merchant scope.
     */
    public function admissibleEvidence(
        string $claimId,
        string $externalReference,
        string $eventType,
        string $currency,
        int $verifiedMinor,
        ?string $claimantReference = null,
        ?string $scopeReference = null,
    ): ?ConversionEvidenceClaimRecord;
}
