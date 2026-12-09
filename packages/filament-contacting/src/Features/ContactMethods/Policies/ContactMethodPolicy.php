<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentContacting\Features\ContactMethods\EntryPoints\Filament\Resources\ContactMethodResource;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class ContactMethodPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('contact-method.viewAny') && OwnerUiScope::canCreate(ContactMethodResource::getModel());
    }

    public function view(Authorizable $user, Model $record): bool
    {
        return $user->can('contact-method.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return $user->can('contact-method.create') && OwnerUiScope::canCreate(ContactMethodResource::getModel());
    }

    public function update(Authorizable $user, Model $record): bool
    {
        return $user->can('contact-method.update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, Model $record): bool
    {
        return $user->can('contact-method.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function export(Authorizable $user): bool
    {
        return $user->can('contact-method.export') && OwnerUiScope::canCreate(ContactMethodResource::getModel());
    }
}
