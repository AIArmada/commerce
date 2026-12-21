<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Ticketing\Features\Passes\Models\PassTransfer;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class PassTransferPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, PassTransfer::class, 'viewAny');
    }

    public function view(Authorizable $user, PassTransfer $passTransfer): bool
    {
        return $this->hasModelPermission($user, PassTransfer::class, 'view') && OwnerUiScope::canAccessRecord($passTransfer);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, PassTransfer::class, 'create') && OwnerUiScope::canCreate(PassTransfer::class);
    }

    public function update(Authorizable $user, PassTransfer $passTransfer): bool
    {
        return $this->hasModelPermission($user, PassTransfer::class, 'update') && OwnerUiScope::canMutateRecord($passTransfer);
    }

    public function delete(Authorizable $user, PassTransfer $passTransfer): bool
    {
        return $this->hasModelPermission($user, PassTransfer::class, 'delete') && OwnerUiScope::canMutateRecord($passTransfer);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, PassTransfer $passTransfer): bool
    {
        return $this->hasModelPermission($user, PassTransfer::class, 'restore') && OwnerUiScope::canMutateRecord($passTransfer);
    }

    public function forceDelete(Authorizable $user, PassTransfer $passTransfer): bool
    {
        return $this->hasModelPermission($user, PassTransfer::class, 'forceDelete') && OwnerUiScope::canMutateRecord($passTransfer);
    }
}
