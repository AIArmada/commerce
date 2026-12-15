<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use AIArmada\Affiliates\Contracts\PayoutSettlementVerifier;
use AIArmada\Affiliates\Data\PayoutSettlementSubject;
use AIArmada\Affiliates\Data\VerifiedPayoutSettlement;
use Carbon\CarbonImmutable;

final class FixturePayoutSettlementVerifier implements PayoutSettlementVerifier
{
    public function verify(PayoutSettlementSubject $subject, string $outcome, ?string $reference): VerifiedPayoutSettlement
    {
        return new VerifiedPayoutSettlement($subject, $outcome, 'fixture', $subject->id, $reference ?? 'fixture-' . $subject->id, CarbonImmutable::now());
    }
}
