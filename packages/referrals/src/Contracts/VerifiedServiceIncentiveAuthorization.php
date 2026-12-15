<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Contracts;

use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;

interface VerifiedServiceIncentiveAuthorization
{
    public function approvalReference(VerifiedMerchantEvent $event, string $inviteId, string $programId, string $frozenTermsHash): ?string;
}
