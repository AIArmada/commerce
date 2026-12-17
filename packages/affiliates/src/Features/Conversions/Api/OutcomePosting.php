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
     * deactivated accrued link does not disqualify an ordinary inheritance.
     * Delegated program inheritance is narrower: it is supported only while
     * the accrued link remains active and the program guard's issued-grant
     * check passes; a deactivated delegated link, or a revoked, expired or
     * unavailable grant, fails closed with no ordinary-membership fallback.
     * The child keeps its true occurrence time, which must not precede the
     * source occurrence. Sources that are unattributed, derived legs,
     * themselves inherited outcomes, rejected, reversed,
     * verified-corrected, or confirmed-fraud disqualified are rejected, so
     * inheritance is one hop from a direct source outcome. Replay by child
     * business key requires the stored child to name this exact source
     * conversion and business key with matching canonical identities; an
     * inherited child cannot be replayed through direct posting.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $provenance
     */
    public function postInherited(string $sourceBusinessKey, string $conversionType, string $businessKey, array $payload = [], array $provenance = []): AffiliateOutcomeResult;
}
