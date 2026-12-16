<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;

interface CreatorPayoutEvidenceReader
{
    /**
     * @return list<CreatorPayoutEvidence>|null null when allocation identity cannot be attested for the obligation
     */
    public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null): ?array;
}
