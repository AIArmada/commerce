<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventoryBackorderPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBackorder::class, 'viewAny');
    }

    public function view(User $user, InventoryBackorder $backorder): bool
    {
        return $this->hasModelPermission($user, InventoryBackorder::class, 'view')
            && OwnerUiScope::canAccessRecord($backorder);
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBackorder::class, 'create')
            && OwnerUiScope::canCreate(InventoryBackorder::class);
    }

    public function update(User $user, InventoryBackorder $backorder): bool
    {
        return $this->hasModelPermission($user, InventoryBackorder::class, 'update')
            && OwnerUiScope::canMutateRecord($backorder);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBackorder::class, 'update')
            && OwnerUiScope::canCreate(InventoryBackorder::class);
    }

    public function delete(User $user, InventoryBackorder $backorder): bool
    {
        return $this->hasModelPermission($user, InventoryBackorder::class, 'delete')
            && OwnerUiScope::canMutateRecord($backorder);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBackorder::class, 'delete')
            && OwnerUiScope::canCreate(InventoryBackorder::class);
    }
}
