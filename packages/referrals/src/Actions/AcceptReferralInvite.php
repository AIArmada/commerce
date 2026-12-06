<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Referrals\Enums\ReferralInviteLandingOutcome;
use AIArmada\Referrals\Exceptions\ReferralInviteNotFoundException;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Support\ReferralContactNormalizer;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;

final class AcceptReferralInvite
{
    use AsAction;

    public function __construct(
        private readonly ResolveReferralInviteLandingAction $landing,
        private readonly ReferralContactNormalizer $normalizer,
    ) {}

    public function handle(string $token, Model $invitee, string $inviteeContact): ReferralInvite
    {
        $result = $this->landing->handle($token, $invitee, $this->normalizer->hash($inviteeContact));

        if ($result->outcome !== ReferralInviteLandingOutcome::Accepted || $result->invite === null) {
            throw ReferralInviteNotFoundException::invalid();
        }

        return $result->invite;
    }
}
