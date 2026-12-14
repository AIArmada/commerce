<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;

interface AcceptedExternalConversionAuthorization
{
    public function assertAccepted(ExternalConversion $draft, AffiliateLifecycleReference $affiliate, int $connectionIdentity): void;
}
