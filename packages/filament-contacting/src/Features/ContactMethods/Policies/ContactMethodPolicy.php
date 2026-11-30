<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ContactMethodPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return $user->can('contact-method.viewAny') && OwnerUiScope::canCreate(ContactMethod::class);
    }

    public function view(Authorizable $user, ContactMethod $record): bool
    {
        return $user->can('contact-method.view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return $user->can('contact-method.create') && OwnerUiScope::canCreate(ContactMethod::class);
    }

    public function update(Authorizable $user, ContactMethod $record): bool
    {
        return $user->can('contact-method.update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, ContactMethod $record): bool
    {
        return $user->can('contact-method.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function export(Authorizable $user): bool
    {
        return $user->can('contact-method.export') && OwnerUiScope::canCreate(ContactMethod::class);
    }
}
