<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class ContactMethodPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, ContactMethod::class, 'viewAny') && OwnerUiScope::canCreate(ContactMethod::class);
    }

    public function view(Authorizable $user, ContactMethod $record): bool
    {
        return $this->hasModelPermission($user, ContactMethod::class, 'view') && OwnerUiScope::canAccessRecord($record, includeGlobal: false);
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, ContactMethod::class, 'create') && OwnerUiScope::canCreate(ContactMethod::class);
    }

    public function update(Authorizable $user, ContactMethod $record): bool
    {
        return $this->hasModelPermission($user, ContactMethod::class, 'update') && OwnerUiScope::canMutateRecord($record);
    }

    public function delete(Authorizable $user, ContactMethod $record): bool
    {
        return $this->hasModelPermission($user, ContactMethod::class, 'delete') && OwnerUiScope::canMutateRecord($record);
    }

    public function deleteAny(Authorizable $user): bool
    {
        return false;
    }

    public function export(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, ContactMethod::class, 'export') && OwnerUiScope::canCreate(ContactMethod::class);
    }
}
