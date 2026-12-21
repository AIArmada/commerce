<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class AddressAreaPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && $this->hasModelPermission($user, AddressArea::class, 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && $this->hasModelPermission($user, AddressArea::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && ! AddressAreaResource::isReadOnly() && $this->hasModelPermission($user, AddressArea::class, 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && ! AddressAreaResource::isReadOnly() && $this->hasModelPermission($user, AddressArea::class, 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.areas.enabled', true) && ! AddressAreaResource::isReadOnly() && $this->hasModelPermission($user, AddressArea::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
