<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\FilamentAddressing\Resources\AddressAreaResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressAreaPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && $user->can('address-area.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && $user->can('address-area.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && ! AddressAreaResource::isReadOnly() && $user->can('address-area.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && ! AddressAreaResource::isReadOnly() && $user->can('address-area.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && ! AddressAreaResource::isReadOnly() && $user->can('address-area.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
