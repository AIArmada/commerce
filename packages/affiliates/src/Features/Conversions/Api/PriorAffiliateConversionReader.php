<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use Carbon\CarbonImmutable;

interface PriorAffiliateConversionReader
{
    /**
     * Whether authoritative confirmed conversions outside the canonical
     * AffiliateConversion ledger already record a prior conversion for the
     * same customer and program at or before the occurrence time.
     * Implementations must scope by the beneficiary owner tuple (both null
     * means global), program and customer identity on the shared connection,
     * count only purchase-like confirmed conversions, and return false when
     * no such evidence exists.
     */
    public function hasPriorAffiliateConversion(?string $ownerType, ?string $ownerId, string $customerType, string $customerId, ?string $programId, CarbonImmutable $occurredAt, int $connectionIdentity): bool;
}
