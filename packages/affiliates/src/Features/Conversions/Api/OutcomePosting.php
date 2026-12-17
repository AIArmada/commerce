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
     * program and owner are derived from the locked source and its current
     * locked attribution; caller-supplied references must match them, and
     * attribution identity drift after the source disqualifies inheritance.
     * Attribution expiry and ordinary program eligibility are evaluated at
     * the locked source occurrence, never at the child occurrence, and a
     * deactivated accrued ordinary link does not disqualify the inheritance.
     * Delegated sources are out of scope and fail closed: a source whose
     * canonical link carries a participation grant (active or deactivated)
     * is rejected with no eligibility fallback, and cross-owner delegated
     * program outcomes remain subject to the pre-existing direct owner
     * reference gate, which this API does not expand. The child keeps its
     * true occurrence time, which must not precede the source occurrence.
     * Only direct outcome postings qualify as sources: cart/commercial
     * allocations, external/verified-service legs, upline, policy-versioned,
     * customer-assignment, corrected, awarded and performance-bonus rows,
     * unattributed or derived rows, inherited outcomes themselves,
     * rejected/reversed rows, and confirmed-fraud rows are rejected, so
     * inheritance is one hop from a direct source outcome. Lock order is
     * source conversion, affiliate, attribution, correction legs, fraud
     * signals. Replay by child business key requires the stored child to
     * name this exact source conversion and business key with matching
     * canonical identities; an inherited child cannot be replayed through
     * direct posting.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    public function postInherited(string $sourceBusinessKey, string $conversionType, string $businessKey, array $payload = [], array $provenance = []): AffiliateOutcomeResult;
}
