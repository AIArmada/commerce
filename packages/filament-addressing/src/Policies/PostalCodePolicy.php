<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Policies;

use AIArmada\Addressing\Features\PostalCodes\Models\PostalCode;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentAddressing\Resources\PostalCodeResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class PostalCodePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && $this->hasModelPermission($user, PostalCode::class, 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && $this->hasModelPermission($user, PostalCode::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && ! PostalCodeResource::isReadOnly() && $this->hasModelPermission($user, PostalCode::class, 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && ! PostalCodeResource::isReadOnly() && $this->hasModelPermission($user, PostalCode::class, 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-addressing.resources.postal_codes.enabled', true) && ! PostalCodeResource::isReadOnly() && $this->hasModelPermission($user, PostalCode::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
