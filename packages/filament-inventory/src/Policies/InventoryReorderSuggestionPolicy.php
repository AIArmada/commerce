<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventoryReorderSuggestionPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryReorderSuggestion::class, 'viewAny');
    }

    public function view(User $user, InventoryReorderSuggestion $suggestion): bool
    {
        return $this->hasModelPermission($user, InventoryReorderSuggestion::class, 'view')
            && OwnerUiScope::canAccessRecord($suggestion);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InventoryReorderSuggestion $suggestion): bool
    {
        return $this->hasModelPermission($user, InventoryReorderSuggestion::class, 'update')
            && OwnerUiScope::canMutateRecord($suggestion);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryReorderSuggestion::class, 'update')
            && OwnerUiScope::canCreate(InventoryReorderSuggestion::class);
    }

    public function delete(User $user, InventoryReorderSuggestion $suggestion): bool
    {
        return $this->hasModelPermission($user, InventoryReorderSuggestion::class, 'delete')
            && OwnerUiScope::canMutateRecord($suggestion);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryReorderSuggestion::class, 'delete')
            && OwnerUiScope::canCreate(InventoryReorderSuggestion::class);
    }
}
