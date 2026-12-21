<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventoryMovementPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryMovement::class, 'viewAny')
            && OwnerUiScope::canCreate(InventoryMovement::class);
    }

    public function view(User $user, InventoryMovement $movement): bool
    {
        return $this->hasModelPermission($user, InventoryMovement::class, 'view')
            && OwnerUiScope::canAccessRecord($movement);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InventoryMovement $movement): bool
    {
        return $this->hasModelPermission($user, InventoryMovement::class, 'update')
            && OwnerUiScope::canMutateRecord($movement);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryMovement::class, 'update')
            && OwnerUiScope::canCreate(InventoryMovement::class);
    }

    public function delete(User $user, InventoryMovement $movement): bool
    {
        return $this->hasModelPermission($user, InventoryMovement::class, 'delete')
            && OwnerUiScope::canMutateRecord($movement);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryMovement::class, 'delete')
            && OwnerUiScope::canCreate(InventoryMovement::class);
    }
}
