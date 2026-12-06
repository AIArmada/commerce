<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;

final readonly class ReadConversionPayoutReservation
{
    public function isOpen(string $conversionId): bool
    {
        return AffiliateConversion::forOwner()->whereKey($conversionId)->first()?->hasOpenPayoutReservation() ?? false;
    }
}
