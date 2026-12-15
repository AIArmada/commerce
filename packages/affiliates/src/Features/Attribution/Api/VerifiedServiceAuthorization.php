<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface VerifiedServiceAuthorization
{
    public function approvalReference(VerifiedMerchantEvent $event, string $route): ?string;
}
