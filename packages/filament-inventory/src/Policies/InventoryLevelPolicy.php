<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentInventory\Resources\InventoryLevelResource;
use Illuminate\Foundation\Auth\User;

final class InventoryLevelPolicy
{
    public function viewAny(User $user): bool
    {
        return FilamentPermission::hasAbility('inventory-level.viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-level.view')
            && $this->canAccess($model);
    }

    public function create(User $user): bool
    {
        return FilamentPermission::hasAbility('inventory-level.create');
    }

    public function update(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-level.update')
            && $this->canMutate($model);
    }

    public function delete(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-level.delete')
            && $this->canMutate($model);
    }

    private function canAccess(mixed $model): bool
    {
        $modelClass = InventoryLevelResource::getModel();

        return $model instanceof $modelClass
            && OwnerUiScope::canAccessRecord($model);
    }

    private function canMutate(mixed $model): bool
    {
        $modelClass = InventoryLevelResource::getModel();

        return $model instanceof $modelClass
            && OwnerUiScope::canMutateRecord($model);
    }
}
