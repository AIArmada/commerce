<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Policies;

use AIArmada\FilamentCommerceSupport\Resources\CurrencyResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class CurrencyPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && $user->can('currency.viewAny');
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && $user->can('currency.view');
    }

    public function create(Authorizable $user): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && ! CurrencyResource::isReadOnly() && $user->can('currency.create');
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && ! CurrencyResource::isReadOnly() && $user->can('currency.update');
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return (bool) config('filament-commerce-support.resources.currencies.enabled', true) && ! CurrencyResource::isReadOnly() && $user->can('currency.delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }
}
