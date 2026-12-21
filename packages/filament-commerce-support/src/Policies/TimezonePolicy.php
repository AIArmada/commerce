<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentCommerceSupport\Resources\TimezoneResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class TimezonePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && $this->hasModelPermission($user, TimezoneResource::getModel(), 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && $this->hasModelPermission($user, TimezoneResource::getModel(), 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && ! TimezoneResource::isReadOnly() && $this->hasModelPermission($user, TimezoneResource::getModel(), 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && ! TimezoneResource::isReadOnly() && $this->hasModelPermission($user, TimezoneResource::getModel(), 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && ! TimezoneResource::isReadOnly() && $this->hasModelPermission($user, TimezoneResource::getModel(), 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
