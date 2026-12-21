<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventoryAllocationPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryAllocation::class, 'viewAny');
    }

    public function view(User $user, InventoryAllocation $allocation): bool
    {
        return $this->hasModelPermission($user, InventoryAllocation::class, 'view')
            && OwnerUiScope::canAccessRecord($allocation);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InventoryAllocation $allocation): bool
    {
        return $this->hasModelPermission($user, InventoryAllocation::class, 'update')
            && OwnerUiScope::canMutateRecord($allocation);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryAllocation::class, 'update')
            && OwnerUiScope::canCreate(InventoryAllocation::class);
    }

    public function delete(User $user, InventoryAllocation $allocation): bool
    {
        return $this->hasModelPermission($user, InventoryAllocation::class, 'delete')
            && OwnerUiScope::canMutateRecord($allocation);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryAllocation::class, 'delete')
            && OwnerUiScope::canCreate(InventoryAllocation::class);
    }
}
