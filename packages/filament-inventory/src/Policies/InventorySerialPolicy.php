<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventorySerialPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventorySerial::class, 'viewAny')
            && OwnerUiScope::canCreate(InventorySerial::class);
    }

    public function view(User $user, InventorySerial $serial): bool
    {
        return $this->hasModelPermission($user, InventorySerial::class, 'view')
            && OwnerUiScope::canAccessRecord($serial);
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, InventorySerial::class, 'create')
            && OwnerUiScope::canCreate(InventorySerial::class);
    }

    public function update(User $user, InventorySerial $serial): bool
    {
        return $this->hasModelPermission($user, InventorySerial::class, 'update')
            && OwnerUiScope::canMutateRecord($serial);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventorySerial::class, 'update')
            && OwnerUiScope::canCreate(InventorySerial::class);
    }

    public function delete(User $user, InventorySerial $serial): bool
    {
        return $this->hasModelPermission($user, InventorySerial::class, 'delete')
            && OwnerUiScope::canMutateRecord($serial);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventorySerial::class, 'delete')
            && OwnerUiScope::canCreate(InventorySerial::class);
    }
}
