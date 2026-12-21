<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Persons\Features\Credentials\Models\CredentialDefinition;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class CredentialDefinitionPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'viewAny');
    }

    public function view(Authorizable $user, CredentialDefinition $credentialDefinition): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'create');
    }

    public function update(Authorizable $user, CredentialDefinition $credentialDefinition): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'update');
    }

    public function delete(Authorizable $user, CredentialDefinition $credentialDefinition): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'deleteAny');
    }

    public function restore(Authorizable $user, CredentialDefinition $credentialDefinition): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'restore');
    }

    public function forceDelete(Authorizable $user, CredentialDefinition $credentialDefinition): bool
    {
        return $this->hasModelPermission($user, CredentialDefinition::class, 'forceDelete');
    }
}
