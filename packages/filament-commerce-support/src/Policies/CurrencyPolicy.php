<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentCommerceSupport\Resources\CurrencyResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class CurrencyPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && $this->hasModelPermission($user, CurrencyResource::getModel(), 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && $this->hasModelPermission($user, CurrencyResource::getModel(), 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && ! CurrencyResource::isReadOnly() && $this->hasModelPermission($user, CurrencyResource::getModel(), 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && ! CurrencyResource::isReadOnly() && $this->hasModelPermission($user, CurrencyResource::getModel(), 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && ! CurrencyResource::isReadOnly() && $this->hasModelPermission($user, CurrencyResource::getModel(), 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
