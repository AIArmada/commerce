<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateReconciliationDiscrepancyPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateReconciliationDiscrepancy::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateReconciliationDiscrepancy $discrepancy): bool
    {
        return $this->hasModelPermission($user, AffiliateReconciliationDiscrepancy::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateReconciliationDiscrepancy $discrepancy): bool
    {
        return $this->hasModelPermission($user, AffiliateReconciliationDiscrepancy::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateReconciliationDiscrepancy $discrepancy): bool
    {
        return false;
    }
}
