<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User;

final class InventoryBatchPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBatch::class, 'viewAny')
            && OwnerUiScope::canCreate(InventoryBatch::class);
    }

    public function view(User $user, InventoryBatch $batch): bool
    {
        return $this->hasModelPermission($user, InventoryBatch::class, 'view')
            && OwnerUiScope::canAccessRecord($batch);
    }

    public function create(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBatch::class, 'create')
            && OwnerUiScope::canCreate(InventoryBatch::class);
    }

    public function update(User $user, InventoryBatch $batch): bool
    {
        return $this->hasModelPermission($user, InventoryBatch::class, 'update')
            && OwnerUiScope::canMutateRecord($batch);
    }

    public function updateAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBatch::class, 'update')
            && OwnerUiScope::canCreate(InventoryBatch::class);
    }

    public function delete(User $user, InventoryBatch $batch): bool
    {
        return $this->hasModelPermission($user, InventoryBatch::class, 'delete')
            && OwnerUiScope::canMutateRecord($batch);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasModelPermission($user, InventoryBatch::class, 'delete')
            && OwnerUiScope::canCreate(InventoryBatch::class);
    }
}
