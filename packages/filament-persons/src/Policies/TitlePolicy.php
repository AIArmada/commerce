<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Persons\Features\Titles\Models\Title;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TitlePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Title::class, 'viewAny');
    }

    public function view(Authorizable $user, Title $title): bool
    {
        return $this->hasModelPermission($user, Title::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Title::class, 'create');
    }

    public function update(Authorizable $user, Title $title): bool
    {
        return $this->hasModelPermission($user, Title::class, 'update');
    }

    public function delete(Authorizable $user, Title $title): bool
    {
        return $this->hasModelPermission($user, Title::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Title::class, 'deleteAny');
    }

    public function restore(Authorizable $user, Title $title): bool
    {
        return $this->hasModelPermission($user, Title::class, 'restore');
    }

    public function forceDelete(Authorizable $user, Title $title): bool
    {
        return $this->hasModelPermission($user, Title::class, 'forceDelete');
    }
}
