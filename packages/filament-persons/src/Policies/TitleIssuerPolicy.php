<?php

declare(strict_types=1);

namespace AIArmada\FilamentPersons\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Persons\Features\Titles\Models\TitleIssuer;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class TitleIssuerPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'viewAny');
    }

    public function view(Authorizable $user, TitleIssuer $titleIssuer): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'create');
    }

    public function update(Authorizable $user, TitleIssuer $titleIssuer): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'update');
    }

    public function delete(Authorizable $user, TitleIssuer $titleIssuer): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'delete');
    }

    public function deleteAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'deleteAny');
    }

    public function restore(Authorizable $user, TitleIssuer $titleIssuer): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'restore');
    }

    public function forceDelete(Authorizable $user, TitleIssuer $titleIssuer): bool
    {
        return $this->hasModelPermission($user, TitleIssuer::class, 'forceDelete');
    }
}
