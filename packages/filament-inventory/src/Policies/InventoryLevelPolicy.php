<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventoryLevelPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLevel::class, 'viewAny');
    }

    public function view(User $user, InventoryLevel $level): bool
    {
        return $this->hasModelPermission($user, InventoryLevel::class, 'view')
            && OwnerUiScope::canAccessRecord($level);
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLevel::class, 'create');
    }

    public function update(User $user, InventoryLevel $level): bool
    {
        return $this->hasModelPermission($user, InventoryLevel::class, 'update')
            && OwnerUiScope::canMutateRecord($level);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLevel::class, 'update')
            && OwnerUiScope::canCreate(InventoryLevel::class);
    }

    public function delete(User $user, InventoryLevel $level): bool
    {
        return $this->hasModelPermission($user, InventoryLevel::class, 'delete')
            && OwnerUiScope::canMutateRecord($level);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryLevel::class, 'delete')
            && OwnerUiScope::canCreate(InventoryLevel::class);
    }
}
