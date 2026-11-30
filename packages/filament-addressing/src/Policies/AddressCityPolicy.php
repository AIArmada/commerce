<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\FilamentAddressing\Resources\AddressCityResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressCityPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && $user->can('address-city.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && $user->can('address-city.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && ! AddressCityResource::isReadOnly() && $user->can('address-city.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && ! AddressCityResource::isReadOnly() && $user->can('address-city.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && ! AddressCityResource::isReadOnly() && $user->can('address-city.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
