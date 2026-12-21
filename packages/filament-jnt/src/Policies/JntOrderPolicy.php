<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class JntOrderPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'viewAny') && OwnerUiScope::canCreate(JntOrder::class);
    }

    public function view(Authorizable $user, JntOrder $order): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'view') && OwnerUiScope::canAccessRecord($order);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'create') && OwnerUiScope::canCreate(JntOrder::class);
    }

    public function update(Authorizable $user, JntOrder $order): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'update') && OwnerUiScope::canMutateRecord($order);
    }

    public function delete(Authorizable $user, JntOrder $order): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'delete') && OwnerUiScope::canMutateRecord($order);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'deleteAny') && OwnerUiScope::canCreate(JntOrder::class);
    }

    public function restore(Authorizable $user, JntOrder $order): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'update') && OwnerUiScope::canMutateRecord($order);
    }

    public function forceDelete(Authorizable $user, JntOrder $order): bool
    {
        return $this->hasModelPermission($user, JntOrder::class, 'delete') && OwnerUiScope::canMutateRecord($order);
    }
}
