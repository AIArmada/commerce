<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferrals\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentReferrals\Persistence\ReferralFilamentScope;
use AIArmada\Referrals\Models\ReferralInvite;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ReferralInvitePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, ReferralInvite::class, 'viewAny');
    }

    public function view(Authorizable $user, ReferralInvite $referralInvite): bool
    {
        return $this->hasModelPermission($user, ReferralInvite::class, 'view') && $this->isInFilamentScope($referralInvite);
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, ReferralInvite $referralInvite): bool
    {
        return $this->hasModelPermission($user, ReferralInvite::class, 'update') && $this->isInFilamentScope($referralInvite);
    }

    public function delete(Authorizable $user, ReferralInvite $referralInvite): bool
    {
        return $this->hasModelPermission($user, ReferralInvite::class, 'delete') && $this->isInFilamentScope($referralInvite);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, ReferralInvite $referralInvite): bool
    {
        return false;
    }

    public function forceDelete(Authorizable $user, ReferralInvite $referralInvite): bool
    {
        return false;
    }

    private function isInFilamentScope(ReferralInvite $referralInvite): bool
    {
        return ReferralInvite::query()->whereIn('program_id', ReferralFilamentScope::scopedProgramIds())->whereKey($referralInvite->getKey())->exists();
    }
}
