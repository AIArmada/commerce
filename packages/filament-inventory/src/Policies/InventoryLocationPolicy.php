<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventoryLocationPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLocation::class, 'viewAny')
            && OwnerUiScope::canCreate(InventoryLocation::class);
    }

    public function view(User $user, InventoryLocation $location): bool
    {
        return $this->hasModelPermission($user, InventoryLocation::class, 'view')
            && OwnerUiScope::canAccessRecord($location);
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLocation::class, 'create')
            && OwnerUiScope::canCreate(InventoryLocation::class);
    }

    public function update(User $user, InventoryLocation $location): bool
    {
        return $this->hasModelPermission($user, InventoryLocation::class, 'update')
            && OwnerUiScope::canMutateRecord($location);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLocation::class, 'update')
            && OwnerUiScope::canCreate(InventoryLocation::class);
    }

    public function delete(User $user, InventoryLocation $location): bool
    {
        return $this->hasModelPermission($user, InventoryLocation::class, 'delete')
            && OwnerUiScope::canMutateRecord($location);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLocation::class, 'delete')
            && OwnerUiScope::canCreate(InventoryLocation::class);
    }
}
