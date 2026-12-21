<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferrals\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Referrals\Models\ReferralProgram;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ReferralProgramPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, ReferralProgram::class, 'viewAny');
    }

    public function view(Authorizable $user, ReferralProgram $referralProgram): bool
    {
        return $this->hasModelPermission($user, ReferralProgram::class, 'view') && OwnerUiScope::canAccessRecord($referralProgram);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, ReferralProgram::class, 'create') && OwnerUiScope::canCreate(ReferralProgram::class);
    }

    public function update(Authorizable $user, ReferralProgram $referralProgram): bool
    {
        return $this->hasModelPermission($user, ReferralProgram::class, 'update') && OwnerUiScope::canMutateRecord($referralProgram);
    }

    public function delete(Authorizable $user, ReferralProgram $referralProgram): bool
    {
        return $this->hasModelPermission($user, ReferralProgram::class, 'delete') && OwnerUiScope::canMutateRecord($referralProgram);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, ReferralProgram $referralProgram): bool
    {
        return $this->hasModelPermission($user, ReferralProgram::class, 'restore') && OwnerUiScope::canMutateRecord($referralProgram);
    }

    public function forceDelete(Authorizable $user, ReferralProgram $referralProgram): bool
    {
        return $this->hasModelPermission($user, ReferralProgram::class, 'forceDelete') && OwnerUiScope::canMutateRecord($referralProgram);
    }
}
