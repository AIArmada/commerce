<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\States\TaxExemptionState\UnderReviewState;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TaxExemptionPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        if (! self::hasPermission($user, 'tax.exemptions.view')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxExemption::class);
    }

    public function view(Authorizable $user, TaxExemption $exemption): bool
    {
        return self::hasPermission($user, 'tax.exemptions.view')
            && OwnerUiScope::canAccessRecord($exemption);
    }

    public function create(Authorizable $user): bool
    {
        if (! self::hasPermission($user, 'tax.exemptions.create')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxExemption::class);
    }

    public function update(Authorizable $user, TaxExemption $exemption): bool
    {
        return self::hasPermission($user, 'tax.exemptions.update')
            && $exemption->isPending()
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function delete(Authorizable $user, TaxExemption $exemption): bool
    {
        return self::hasPermission($user, 'tax.exemptions.delete')
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function deleteAny(Authorizable $user): bool
    {
        if (! self::hasPermission($user, 'tax.exemptions.delete')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxExemption::class);
    }

    public function approve(Authorizable $user, TaxExemption $exemption): bool
    {
        return self::hasPermission($user, 'tax.exemptions.approve')
            && ($exemption->isPending() || $exemption->status instanceof UnderReviewState)
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function reject(Authorizable $user, TaxExemption $exemption): bool
    {
        return self::hasPermission($user, 'tax.exemptions.reject')
            && ($exemption->isPending() || $exemption->status instanceof UnderReviewState)
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function renew(Authorizable $user, TaxExemption $exemption): bool
    {
        return self::hasPermission($user, 'tax.exemptions.renew')
            && $exemption->isApproved()
            && OwnerUiScope::canMutateRecord($exemption);
    }

    public function download(Authorizable $user, TaxExemption $exemption): bool
    {
        return self::hasPermission($user, 'tax.exemptions.download')
            && OwnerUiScope::canAccessRecord($exemption);
    }

    private static function hasPermission(Authorizable $user, string $permission): bool
    {
        // Gate abilities are the package convention (table/page actions, settings
        // page, and HasPageAuthz all check `$user->can('tax.*')`). Spatie's
        // hasPermissionTo() throws for unseeded permissions instead of denying.
        return $user->can($permission);
    }
}
