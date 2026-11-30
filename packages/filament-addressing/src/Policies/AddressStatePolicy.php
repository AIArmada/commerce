<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\FilamentAddressing\Resources\AddressStateResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressStatePolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && $user->can('address-state.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && $user->can('address-state.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && ! AddressStateResource::isReadOnly() && $user->can('address-state.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && ! AddressStateResource::isReadOnly() && $user->can('address-state.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && ! AddressStateResource::isReadOnly() && $user->can('address-state.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
