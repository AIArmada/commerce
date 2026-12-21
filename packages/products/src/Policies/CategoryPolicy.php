<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\Category;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class CategoryPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Category::class, 'viewAny');
    }

    public function view(mixed $user, Category $category): bool
    {
        return $this->hasModelPermission($user, Category::class, 'view')
            && $this->canAccess($category);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Category::class, 'create');
    }

    public function update(mixed $user, Category $category): bool
    {
        return $this->hasModelPermission($user, Category::class, 'update')
            && $this->canAccess($category);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Category::class, 'update');
    }

    public function delete(mixed $user, Category $category): bool
    {
        if ($category->products()->exists()) {
            return false;
        }

        return $this->hasModelPermission($user, Category::class, 'delete')
            && $this->canAccess($category);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Category::class, 'delete');
    }
}
