<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\FilamentAddressing\Resources\PostalCodeResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class PostalCodePolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && $user->can('postal-code.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && $user->can('postal-code.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && ! PostalCodeResource::isReadOnly() && $user->can('postal-code.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && ! PostalCodeResource::isReadOnly() && $user->can('postal-code.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && ! PostalCodeResource::isReadOnly() && $user->can('postal-code.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
