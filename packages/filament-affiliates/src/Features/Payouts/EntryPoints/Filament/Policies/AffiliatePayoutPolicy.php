<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

class AffiliatePayoutPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliatePayout $payout): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'create');
    }

    public function update(Authorizable $user, AffiliatePayout $payout): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'update');
    }

    public function delete(Authorizable $user, AffiliatePayout $payout): bool
    {
        return false;
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'deleteAny');
    }

    public function forceDelete(Authorizable $user, AffiliatePayout $payout): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'forceDelete');
    }

    public function forceDeleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'forceDeleteAny');
    }

    public function restore(Authorizable $user, AffiliatePayout $payout): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'restore');
    }

    public function restoreAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'restoreAny');
    }

    public function reorder(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'reorder');
    }

    public function export(Authorizable $user, AffiliatePayout $payout): bool
    {
        return $this->hasModelPermission($user, AffiliatePayout::class, 'export');
    }
}
