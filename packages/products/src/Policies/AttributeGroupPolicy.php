<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\AttributeGroup;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class AttributeGroupPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeGroup::class, 'viewAny');
    }

    public function view(mixed $user, AttributeGroup $group): bool
    {
        return $this->hasModelPermission($user, AttributeGroup::class, 'view')
            && $this->canAccess($group);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeGroup::class, 'create');
    }

    public function update(mixed $user, AttributeGroup $group): bool
    {
        return $this->hasModelPermission($user, AttributeGroup::class, 'update')
            && $this->canAccess($group);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeGroup::class, 'update');
    }

    public function delete(mixed $user, AttributeGroup $group): bool
    {
        return $this->hasModelPermission($user, AttributeGroup::class, 'delete')
            && $this->canAccess($group);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeGroup::class, 'delete');
    }
}
