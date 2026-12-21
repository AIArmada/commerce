<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxRate;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TaxRatePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxRate::class, 'viewAny')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxRate::class);
    }

    public function view(Authorizable $user, TaxRate $rate): bool
    {
        return $this->hasModelPermission($user, TaxRate::class, 'view')
            && OwnerUiScope::canAccessRecord($rate);
    }

    public function create(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxRate::class, 'create')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxRate::class);
    }

    public function update(Authorizable $user, TaxRate $rate): bool
    {
        return $this->hasModelPermission($user, TaxRate::class, 'update')
            && OwnerUiScope::canMutateRecord($rate);
    }

    public function delete(Authorizable $user, TaxRate $rate): bool
    {
        return $this->hasModelPermission($user, TaxRate::class, 'delete')
            && OwnerUiScope::canMutateRecord($rate);
    }

    public function deleteAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxRate::class, 'delete')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxRate::class);
    }
}
