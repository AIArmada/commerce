<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class PassHolderPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, PassHolder::class, 'viewAny');
    }

    public function view(Authorizable $user, PassHolder $passHolder): bool
    {
        return $this->hasModelPermission($user, PassHolder::class, 'view') && OwnerUiScope::canAccessRecord($passHolder);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, PassHolder::class, 'create') && OwnerUiScope::canCreate(PassHolder::class);
    }

    public function update(Authorizable $user, PassHolder $passHolder): bool
    {
        return $this->hasModelPermission($user, PassHolder::class, 'update') && OwnerUiScope::canMutateRecord($passHolder);
    }

    public function delete(Authorizable $user, PassHolder $passHolder): bool
    {
        return $this->hasModelPermission($user, PassHolder::class, 'delete') && OwnerUiScope::canMutateRecord($passHolder);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, PassHolder $passHolder): bool
    {
        return $this->hasModelPermission($user, PassHolder::class, 'restore') && OwnerUiScope::canMutateRecord($passHolder);
    }

    public function forceDelete(Authorizable $user, PassHolder $passHolder): bool
    {
        return $this->hasModelPermission($user, PassHolder::class, 'forceDelete') && OwnerUiScope::canMutateRecord($passHolder);
    }
}
