<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Api;

use Carbon\CarbonImmutable;

interface PayoutAllocationEvidence
{
    /**
     * Canonical read-only payout allocation evidence for one conversion.
     * Verified payment requires a completed payout with settlement proof and
     * a settled conversion matching the payout owner, affiliate, payer,
     * currency, count and total.
     *
     * @return array<string, mixed>|null
     */
    public function forConversion(string $conversionId, ?CarbonImmutable $asOf = null): ?array;

    /**
     * Allocation evidence for every conversion carrying the source
     * (external) reference, owner-scoped to the current owner context.
     *
     * @return list<array<string, mixed>>
     */
    public function forSourceReference(string $externalReference, ?CarbonImmutable $asOf = null, int $limit = 500): array;
}
