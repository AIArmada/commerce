<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\FilamentAddressing\Resources\AddressCountryResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressCountryPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && $user->can('address-country.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && $user->can('address-country.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && ! AddressCountryResource::isReadOnly() && $user->can('address-country.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && ! AddressCountryResource::isReadOnly() && $user->can('address-country.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && ! AddressCountryResource::isReadOnly() && $user->can('address-country.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
