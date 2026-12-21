<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Policies\PassTransferPolicy as DomainPassTransferPolicy;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Foundation\Auth\User;

final class PassPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Pass::class, 'viewAny');
    }

    public function view(Authorizable $user, Pass $pass): bool
    {
        return $this->hasModelPermission($user, Pass::class, 'view') && OwnerUiScope::canAccessRecord($pass);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Pass::class, 'create') && OwnerUiScope::canCreate(Pass::class);
    }

    public function update(Authorizable $user, Pass $pass): bool
    {
        return $this->hasModelPermission($user, Pass::class, 'update') && OwnerUiScope::canMutateRecord($pass);
    }

    public function delete(Authorizable $user, Pass $pass): bool
    {
        return $this->hasModelPermission($user, Pass::class, 'delete') && OwnerUiScope::canMutateRecord($pass);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function restore(Authorizable $user, Pass $pass): bool
    {
        return $this->hasModelPermission($user, Pass::class, 'restore') && OwnerUiScope::canMutateRecord($pass);
    }

    public function forceDelete(Authorizable $user, Pass $pass): bool
    {
        return $this->hasModelPermission($user, Pass::class, 'forceDelete') && OwnerUiScope::canMutateRecord($pass);
    }

    public function transfer(mixed $user, Pass $pass): bool
    {
        return $user instanceof User && (new DomainPassTransferPolicy)->transfer($user, $pass);
    }
}
