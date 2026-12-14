<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;

interface AcceptedExternalConversionAuthorization
{
    public function requiresAcceptedLeg(string $source): bool;

    public function assertAccepted(ExternalConversion $draft, AffiliateLifecycleReference $affiliate, int $connectionIdentity): void;

    public function assertReversal(string $legId, string $affiliateId, int $connectionIdentity): void;

    public function assertAdjustment(string $legId, string $affiliateId, string $adjustmentReference, int $deltaRevenueMinor, int $deltaCommissionMinor, int $connectionIdentity): void;
}
