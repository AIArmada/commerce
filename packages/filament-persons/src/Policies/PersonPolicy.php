<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Persons\Models\Person;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class PersonPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Person::class, 'viewAny');
    }

    public function view(Authorizable $user, Person $person): bool
    {
        return $this->hasModelPermission($user, Person::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Person::class, 'create');
    }

    public function update(Authorizable $user, Person $person): bool
    {
        return $this->hasModelPermission($user, Person::class, 'update');
    }

    public function reorder(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Person::class, 'update');
    }

    public function delete(Authorizable $user, Person $person): bool
    {
        return $this->hasModelPermission($user, Person::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Person::class, 'deleteAny');
    }

    public function restore(Authorizable $user, Person $person): bool
    {
        return $this->hasModelPermission($user, Person::class, 'restore');
    }

    public function forceDelete(Authorizable $user, Person $person): bool
    {
        return $this->hasModelPermission($user, Person::class, 'forceDelete');
    }
}
