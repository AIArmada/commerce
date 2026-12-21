<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\Variant;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class VariantPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Variant::class, 'viewAny');
    }

    public function view(mixed $user, Variant $variant): bool
    {
        return $this->hasModelPermission($user, Variant::class, 'view')
            && $this->canAccess($variant);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Variant::class, 'create');
    }

    public function update(mixed $user, Variant $variant): bool
    {
        return $this->hasModelPermission($user, Variant::class, 'update')
            && $this->canAccess($variant);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Variant::class, 'update');
    }

    public function delete(mixed $user, Variant $variant): bool
    {
        return $this->hasModelPermission($user, Variant::class, 'delete')
            && $this->canAccess($variant);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Variant::class, 'delete');
    }
}
