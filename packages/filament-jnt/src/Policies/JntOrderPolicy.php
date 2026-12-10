<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentJnt\Resources\JntOrderResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class JntOrderPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('jnt-order.viewAny') && OwnerUiScope::canCreate(JntOrderResource::getModel());
    }

    public function view(Authorizable $user, Model $order): bool
    {
        return $user->can('jnt-order.view') && OwnerUiScope::canAccessRecord($order);
    }

    public function create(Authorizable $user): bool
    {
        return $user->can('jnt-order.create') && OwnerUiScope::canCreate(JntOrderResource::getModel());
    }

    public function update(Authorizable $user, Model $order): bool
    {
        return $user->can('jnt-order.update') && OwnerUiScope::canMutateRecord($order);
    }

    public function delete(Authorizable $user, Model $order): bool
    {
        return $user->can('jnt-order.delete') && OwnerUiScope::canMutateRecord($order);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $user->can('jnt-order.deleteAny') && OwnerUiScope::canCreate(JntOrderResource::getModel());
    }

    public function restore(Authorizable $user, Model $order): bool
    {
        return $user->can('jnt-order.update') && OwnerUiScope::canMutateRecord($order);
    }

    public function forceDelete(Authorizable $user, Model $order): bool
    {
        return $user->can('jnt-order.delete') && OwnerUiScope::canMutateRecord($order);
    }
}
