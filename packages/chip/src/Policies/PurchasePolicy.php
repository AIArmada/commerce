<?php

declare(strict_types=1);

namespace AIArmada\Chip\Policies;

use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PurchasePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'viewAny')
            && OwnerUiScope::canCreate(Purchase::class);
    }

    public function view(mixed $user, Purchase $purchase): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'view')
            && OwnerUiScope::canAccessRecord($purchase);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'create')
            && OwnerUiScope::canCreate(Purchase::class);
    }

    public function update(mixed $user, Purchase $purchase): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'update')
            && OwnerUiScope::canMutateRecord($purchase);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'update')
            && OwnerUiScope::canCreate(Purchase::class);
    }

    public function delete(mixed $user, Purchase $purchase): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'delete')
            && OwnerUiScope::canMutateRecord($purchase);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'delete')
            && OwnerUiScope::canCreate(Purchase::class);
    }

    public function restore(mixed $user, Purchase $purchase): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'restore')
            && OwnerUiScope::canMutateRecord($purchase);
    }

    public function forceDelete(mixed $user, Purchase $purchase): bool
    {
        return $this->hasModelPermission($user, Purchase::class, 'forceDelete')
            && OwnerUiScope::canMutateRecord($purchase);
    }
}
