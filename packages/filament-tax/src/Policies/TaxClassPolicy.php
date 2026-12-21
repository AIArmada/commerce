<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxClass;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TaxClassPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxClass::class, 'viewAny')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxClass::class);
    }

    public function view(Authorizable $user, TaxClass $class): bool
    {
        return $this->hasModelPermission($user, TaxClass::class, 'view')
            && OwnerUiScope::canAccessRecord($class);
    }

    public function create(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxClass::class, 'create')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxClass::class);
    }

    public function update(Authorizable $user, TaxClass $class): bool
    {
        return $this->hasModelPermission($user, TaxClass::class, 'update')
            && OwnerUiScope::canMutateRecord($class);
    }

    public function delete(Authorizable $user, TaxClass $class): bool
    {
        return $this->hasModelPermission($user, TaxClass::class, 'delete')
            && OwnerUiScope::canMutateRecord($class);
    }

    public function deleteAny(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxClass::class, 'delete')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxClass::class);
    }

    public function reorder(Authorizable $user): bool
    {
        if (! $this->hasModelPermission($user, TaxClass::class, 'update')) {
            return false;
        }

        return OwnerUiScope::canCreate(TaxClass::class);
    }
}
