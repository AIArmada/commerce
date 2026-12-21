<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\Collection;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class CollectionPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Collection::class, 'viewAny');
    }

    public function view(mixed $user, Collection $collection): bool
    {
        return $this->hasModelPermission($user, Collection::class, 'view')
            && $this->canAccess($collection);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Collection::class, 'create');
    }

    public function update(mixed $user, Collection $collection): bool
    {
        return $this->hasModelPermission($user, Collection::class, 'update')
            && $this->canAccess($collection);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Collection::class, 'update');
    }

    public function delete(mixed $user, Collection $collection): bool
    {
        return $this->hasModelPermission($user, Collection::class, 'delete')
            && $this->canAccess($collection);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Collection::class, 'delete');
    }
}
