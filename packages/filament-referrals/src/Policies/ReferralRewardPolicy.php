<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferrals\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentReferrals\Persistence\ReferralFilamentScope;
use AIArmada\Referrals\Models\ReferralReward;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ReferralRewardPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, ReferralReward::class, 'viewAny');
    }

    public function view(Authorizable $user, ReferralReward $referralReward): bool
    {
        return $this->hasModelPermission($user, ReferralReward::class, 'view') && $this->isInFilamentScope($referralReward);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, ReferralReward $referralReward): bool
    {
        return $this->hasModelPermission($user, ReferralReward::class, 'update') && $this->isInFilamentScope($referralReward);
    }

    public function delete(Authorizable $user, ReferralReward $referralReward): bool
    {
        return $this->hasModelPermission($user, ReferralReward::class, 'delete') && $this->isInFilamentScope($referralReward);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, ReferralReward $referralReward): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, ReferralReward $referralReward): bool
    {
        return false;
    }

    private function isInFilamentScope(ReferralReward $referralReward): bool
    {
        return ReferralReward::query()->whereIn('program_id', ReferralFilamentScope::scopedProgramIds())->whereKey($referralReward->getKey())->exists();
    }
}
