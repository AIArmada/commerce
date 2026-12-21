<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentAddressing\Resources\AddressStateResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressStatePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && $this->hasModelPermission($user, State::class, 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && $this->hasModelPermission($user, State::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && ! AddressStateResource::isReadOnly() && $this->hasModelPermission($user, State::class, 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && ! AddressStateResource::isReadOnly() && $this->hasModelPermission($user, State::class, 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.states.enabled', true) && ! AddressStateResource::isReadOnly() && $this->hasModelPermission($user, State::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
