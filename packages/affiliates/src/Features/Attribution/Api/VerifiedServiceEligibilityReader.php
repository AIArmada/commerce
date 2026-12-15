<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface VerifiedServiceEligibilityReader
{
    public function read(VerifiedMerchantEvent $event, string $route): ?VerifiedServiceEligibility;
}
