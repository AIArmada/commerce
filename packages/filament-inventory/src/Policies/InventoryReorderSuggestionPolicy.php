<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Inventory\Features\Replenishment\Api\ReplenishmentApi;
use Illuminate\Foundation\Auth\User;

final class InventoryReorderSuggestionPolicy
{
    public function viewAny(User $user): bool
    {
        return FilamentPermission::hasAbility('inventory-reorder-suggestion.viewAny');
    }

    public function view(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-reorder-suggestion.view')
            && $this->canAccess($model);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-reorder-suggestion.update')
            && $this->canMutate($model);
    }

    public function delete(User $user, mixed $model): bool
    {
        return FilamentPermission::hasAbility('inventory-reorder-suggestion.delete')
            && $this->canMutate($model);
    }

    private function canAccess(mixed $model): bool
    {
        $modelClass = ModelClassGuard::assertModelClass(app(ReplenishmentApi::class)->inventoryReorderSuggestionModelClass());

        return $model instanceof $modelClass
            && OwnerUiScope::canAccessRecord($model);
    }

    private function canMutate(mixed $model): bool
    {
        $modelClass = ModelClassGuard::assertModelClass(app(ReplenishmentApi::class)->inventoryReorderSuggestionModelClass());

        return $model instanceof $modelClass
            && OwnerUiScope::canMutateRecord($model);
    }
}
