<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\AttributeSet;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class AttributeSetPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeSet::class, 'viewAny');
    }

    public function view(mixed $user, AttributeSet $set): bool
    {
        return $this->hasModelPermission($user, AttributeSet::class, 'view')
            && $this->canAccess($set);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeSet::class, 'create');
    }

    public function update(mixed $user, AttributeSet $set): bool
    {
        return $this->hasModelPermission($user, AttributeSet::class, 'update')
            && $this->canAccess($set);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeSet::class, 'update');
    }

    public function delete(mixed $user, AttributeSet $set): bool
    {
        return $this->hasModelPermission($user, AttributeSet::class, 'delete')
            && $this->canAccess($set);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, AttributeSet::class, 'delete');
    }
}
