<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentAddressing\Resources\AddressResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.addresses.enabled', false) && $user->can('address.viewAny') && OwnerUiScope::canCreate(AddressResource::getModel());
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.addresses.enabled', false) && $user->can('address.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.addresses.enabled', false) && ! AddressResource::isReadOnly() && $user->can('address.create') && OwnerUiScope::canCreate(AddressResource::getModel());
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.addresses.enabled', false) && ! AddressResource::isReadOnly() && $user->can('address.update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.addresses.enabled', false) && ! AddressResource::isReadOnly() && $user->can('address.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
