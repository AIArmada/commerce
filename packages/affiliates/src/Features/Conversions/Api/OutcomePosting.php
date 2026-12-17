<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Affiliates\Data\AffiliateOutcomeResult;

interface OutcomePosting
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    public function post(?string $attributionId, string $conversionType, string $businessKey, array $payload = [], ?string $affiliateId = null, array $provenance = []): AffiliateOutcomeResult;

    /**
     * Record a child outcome that inherits provenance from a persisted source outcome.
     *
     * The source is identified by the business key it was posted with and is
     * locked in the posting transaction. Affiliate, attribution, link,
     * program and owner are derived from the locked source and its
     * attribution; caller-supplied references must match them. Attribution
     * expiry and program eligibility are evaluated at the locked source
     * occurrence, never at the child occurrence, and a deactivated accrued
     * link does not disqualify the inheritance. The child keeps its true
     * occurrence time, which must not precede the source occurrence.
     * Sources that are unattributed, derived legs, rejected, reversed,
     * verified-corrected, or confirmed-fraud disqualified are rejected.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    public function postInherited(string $sourceBusinessKey, string $conversionType, string $businessKey, array $payload = [], array $provenance = []): AffiliateOutcomeResult;
}
