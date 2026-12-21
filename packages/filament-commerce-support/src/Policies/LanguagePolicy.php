<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentCommerceSupport\Resources\LanguageResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class LanguagePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && $this->hasModelPermission($user, LanguageResource::getModel(), 'viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && $this->hasModelPermission($user, LanguageResource::getModel(), 'view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && ! LanguageResource::isReadOnly() && $this->hasModelPermission($user, LanguageResource::getModel(), 'create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && ! LanguageResource::isReadOnly() && $this->hasModelPermission($user, LanguageResource::getModel(), 'update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && ! LanguageResource::isReadOnly() && $this->hasModelPermission($user, LanguageResource::getModel(), 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
