<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\States\TaxExemptionState\UnderReviewState;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TaxExemptionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxExemption::class, 'viewAny')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxExemption::class);
    }

    public function view(Authorizable $user, TaxExemption $exemption): bool
    {
        return $this->hasModelPermission($user, TaxExemption::class, 'view')
            && OwnerUiScope::canAccessRecord($exemption);
    }

    public function create(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxExemption::class, 'create')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxExemption::class);
    }

    public function update(Authorizable $user, TaxExemption $exemption): bool
    {
        return $this->hasModelPermission($user, TaxExemption::class, 'update')
            && $exemption->isPending()
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function delete(Authorizable $user, TaxExemption $exemption): bool
    {
        return $this->hasModelPermission($user, TaxExemption::class, 'delete')
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function deleteAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxExemption::class, 'delete')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxExemption::class);
    }

    public function approve(Authorizable $user, TaxExemption $exemption): bool
    {
        return $this->hasModelPermission($user, TaxExemption::class, 'approve')
            && ($exemption->isPending() || $exemption->status instanceof UnderReviewState)
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function reject(Authorizable $user, TaxExemption $exemption): bool
    {
        return $this->hasModelPermission($user, TaxExemption::class, 'reject')
            && ($exemption->isPending() || $exemption->status instanceof UnderReviewState)
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function renew(Authorizable $user, TaxExemption $exemption): bool
    {
        return $this->hasModelPermission($user, TaxExemption::class, 'renew')
            && $exemption->isApproved()
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function download(Authorizable $user, TaxExemption $exemption): bool
    {
        return $this->hasModelPermission($user, TaxExemption::class, 'download')
            && OwnerUiScope::canAccessRecord($exemption);
    }
}
