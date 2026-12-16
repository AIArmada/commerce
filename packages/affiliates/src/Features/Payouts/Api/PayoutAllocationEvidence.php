<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Api;

interface PayoutAllocationEvidence
{
    /**
     * Canonical read-only payout allocation evidence for one conversion.
     * Verified payment requires a completed payout with settlement
     * confirmation evidence; approved or fulfilled states alone never
     * count as paid.
     *
     * @return array<string, mixed>|null
     */
    public function forConversion(string $conversionId): ?array;

    /**
     * Allocation evidence for every conversion carrying the source
     * (external) reference, owner-scoped to the current owner context.
     *
     * @return list<array<string, mixed>>
     */
    public function forSourceReference(string $externalReference): array;
}
