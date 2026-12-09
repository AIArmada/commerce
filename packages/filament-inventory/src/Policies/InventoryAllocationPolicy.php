<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentInventory\Resources\InventoryAllocationResource;
use Illuminate\Foundation\Auth\User;

final class InventoryAllocationPolicy
{
    public function viewAny(User $user): bool
    {
        return FilamentPermission::hasAbility('inventory-allocation.viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-allocation.view')
            && $this->canAccess($model);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-allocation.update')
            && $this->canMutate($model);
    }

    public function delete(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-allocation.delete')
            && $this->canMutate($model);
    }

    private function canAccess(mixed $model): bool
    {
        $modelClass = InventoryAllocationResource::getModel();

        return $model instanceof $modelClass
            && OwnerUiScope::canAccessRecord($model);
    }

    private function canMutate(mixed $model): bool
    {
        $modelClass = InventoryAllocationResource::getModel();

        return $model instanceof $modelClass
            && OwnerUiScope::canMutateRecord($model);
    }
}
