<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions\Results;

use AIArmada\Referrals\Enums\ReferralInviteLandingOutcome;
use AIArmada\Referrals\Models\ReferralInvite;

final readonly class ReferralInviteLandingResult
{
    public function __construct(
        public ReferralInviteLandingOutcome $outcome,
        public ?ReferralInvite $invite = null,
    ) {}
}
