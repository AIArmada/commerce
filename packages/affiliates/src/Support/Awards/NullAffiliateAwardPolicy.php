<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Awards;

use AIArmada\Affiliates\Contracts\AffiliateAwardPolicy;
use AIArmada\Affiliates\Data\AffiliateAwardDecision;
use AIArmada\Affiliates\Data\AffiliateAwardProposal;
use AIArmada\Affiliates\Data\AwardRecipient;

final class NullAffiliateAwardPolicy implements AffiliateAwardPolicy
{
    public function decide(AwardRecipient $recipient, AffiliateAwardProposal $proposal): AffiliateAwardDecision
    {
        return AffiliateAwardDecision::deny('award_host_policy_unbound');
    }
}
