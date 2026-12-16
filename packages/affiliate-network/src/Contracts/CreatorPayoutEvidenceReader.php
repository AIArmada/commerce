<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;

interface CreatorPayoutEvidenceReader
{
    /**
     * @return list<CreatorPayoutEvidence>
     */
    public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency): array;
}
