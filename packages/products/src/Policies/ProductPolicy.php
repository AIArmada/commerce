<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class ProductPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Product::class, 'viewAny');
    }

    public function view(mixed $user, Product $product): bool
    {
        return $this->hasModelPermission($user, Product::class, 'view')
            && $this->canAccess($product);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Product::class, 'create');
    }

    public function update(mixed $user, Product $product): bool
    {
        return $this->hasModelPermission($user, Product::class, 'update')
            && $this->canAccess($product);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Product::class, 'updateAny');
    }

    public function delete(mixed $user, Product $product): bool
    {
        return $this->hasModelPermission($user, Product::class, 'delete')
            && $this->canAccess($product);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Product::class, 'delete');
    }

    public function duplicate(mixed $user, Product $product): bool
    {
        return $this->hasModelPermission($user, Product::class, 'duplicate')
            && $this->canAccess($product);
    }
}
