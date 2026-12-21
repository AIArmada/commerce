<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentAddressing\Resources\AddressCountryResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressCountryPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && $this->hasModelPermission($user, AddressCountry::class, 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && $this->hasModelPermission($user, AddressCountry::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && ! AddressCountryResource::isReadOnly() && $this->hasModelPermission($user, AddressCountry::class, 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && ! AddressCountryResource::isReadOnly() && $this->hasModelPermission($user, AddressCountry::class, 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.countries.enabled', true) && ! AddressCountryResource::isReadOnly() && $this->hasModelPermission($user, AddressCountry::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
