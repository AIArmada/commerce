<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\Attribute;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class AttributePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Attribute::class, 'viewAny');
    }

    public function view(mixed $user, Attribute $attribute): bool
    {
        return $this->hasModelPermission($user, Attribute::class, 'view')
            && $this->canAccess($attribute);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Attribute::class, 'create');
    }

    public function update(mixed $user, Attribute $attribute): bool
    {
        return $this->hasModelPermission($user, Attribute::class, 'update')
            && $this->canAccess($attribute);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Attribute::class, 'update');
    }

    public function delete(mixed $user, Attribute $attribute): bool
    {
        return $this->hasModelPermission($user, Attribute::class, 'delete')
            && $this->canAccess($attribute);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Attribute::class, 'delete');
    }
}
