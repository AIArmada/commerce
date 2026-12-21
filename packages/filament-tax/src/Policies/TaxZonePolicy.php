<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TaxZonePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxZone::class, 'viewAny')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxZone::class);
    }

    public function view(Authorizable $user, TaxZone $zone): bool
    {
        return $this->hasModelPermission($user, TaxZone::class, 'view')
            && OwnerUiScope::canAccessRecord($zone);
    }

    public function create(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxZone::class, 'create')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxZone::class);
    }

    public function update(Authorizable $user, TaxZone $zone): bool
    {
        return $this->hasModelPermission($user, TaxZone::class, 'update')
            && OwnerUiScope::canMutateRecord($zone);
    }

    public function delete(Authorizable $user, TaxZone $zone): bool
    {
        return $this->hasModelPermission($user, TaxZone::class, 'delete')
            && OwnerUiScope::canMutateRecord($zone);
    }

    public function deleteAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxZone::class, 'delete')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxZone::class);
    }
}
