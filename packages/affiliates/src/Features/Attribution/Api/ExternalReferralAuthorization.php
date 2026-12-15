<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface ExternalReferralAuthorization
{
    public function allows(string $trackingLinkId, string $publicLinkId): bool;
}
