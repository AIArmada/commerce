<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Policies;

use AIArmada\FilamentCommerceSupport\Resources\TimezoneResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class TimezonePolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && $user->can('timezone.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && $user->can('timezone.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && ! TimezoneResource::isReadOnly() && $user->can('timezone.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && ! TimezoneResource::isReadOnly() && $user->can('timezone.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.timezones.enabled', true) && ! TimezoneResource::isReadOnly() && $user->can('timezone.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
