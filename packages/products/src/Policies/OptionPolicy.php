<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\Option;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class OptionPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Option::class, 'viewAny');
    }

    public function view(mixed $user, Option $option): bool
    {
        return $this->hasModelPermission($user, Option::class, 'view')
            && $this->canAccess($option);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Option::class, 'create');
    }

    public function update(mixed $user, Option $option): bool
    {
        return $this->hasModelPermission($user, Option::class, 'update')
            && $this->canAccess($option);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Option::class, 'update');
    }

    public function delete(mixed $user, Option $option): bool
    {
        return $this->hasModelPermission($user, Option::class, 'delete')
            && $this->canAccess($option);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Option::class, 'delete');
    }
}
