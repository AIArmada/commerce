<?php

declare(strict_types=1);

namespace AIArmada\Products\Policies;

use AIArmada\Products\Models\Product;
use AIArmada\Products\Policies\Concerns\HandlesOwnerScoping;
use Illuminate\Auth\Access\HandlesAuthorization;

final class ProductPolicy
{
    use HandlesAuthorization;
    use HandlesOwnerScoping;

    private function canAccessProduct(Product $product): bool
    {
        return $this->canAccess($product);
    }

    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function view(mixed $user, Product $product): bool
    {
        return $this->canAccessProduct($product);
    }

    public function create(mixed $user): bool
    {
        return true;
    }

    public function update(mixed $user, Product $product): bool
    {
        return $this->canAccessProduct($product);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->viewAny($user);
    }

    public function delete(mixed $user, Product $product): bool
    {
        return $this->canAccessProduct($product);
    }

    public function duplicate(mixed $user, Product $product): bool
    {
        return $this->view($user, $product);
    }
}
