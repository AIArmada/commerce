<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Policies;

use AIArmada\FilamentCommerceSupport\Resources\LanguageResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class LanguagePolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && $user->can('language.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && $user->can('language.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && ! LanguageResource::isReadOnly() && $user->can('language.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && ! LanguageResource::isReadOnly() && $user->can('language.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.languages.enabled', true) && ! LanguageResource::isReadOnly() && $user->can('language.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
