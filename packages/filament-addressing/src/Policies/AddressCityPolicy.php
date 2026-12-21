<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentAddressing\Resources\AddressCityResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressCityPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && $this->hasModelPermission($user, City::class, 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && $this->hasModelPermission($user, City::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && ! AddressCityResource::isReadOnly() && $this->hasModelPermission($user, City::class, 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && ! AddressCityResource::isReadOnly() && $this->hasModelPermission($user, City::class, 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.cities.enabled', true) && ! AddressCityResource::isReadOnly() && $this->hasModelPermission($user, City::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
