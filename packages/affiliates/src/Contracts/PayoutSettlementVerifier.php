<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use AIArmada\Affiliates\Data\PayoutSettlementSubject;
use AIArmada\Affiliates\Data\VerifiedPayoutSettlement;

interface PayoutSettlementVerifier
{
    public function verify(PayoutSettlementSubject $subject, string $outcome, ?string $reference): ?VerifiedPayoutSettlement;
}
