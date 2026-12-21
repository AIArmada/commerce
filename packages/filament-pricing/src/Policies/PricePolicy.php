<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\Price;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PricePolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Price::class, 'viewAny');
    }

    public function view(mixed $user, Price $price): bool
    {
        return $this->hasModelPermission($user, Price::class, 'view')
            && $this->canAccess($price);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Price::class, 'create');
    }

    public function update(mixed $user, Price $price): bool
    {
        return $this->hasModelPermission($user, Price::class, 'update')
            && $this->canMutate($price);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Price::class, 'updateAny');
    }

    public function delete(mixed $user, Price $price): bool
    {
        return $this->hasModelPermission($user, Price::class, 'delete')
            && $this->canMutate($price);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Price::class, 'delete');
    }

    public function duplicate(mixed $user, Price $price): bool
    {
        return $this->hasModelPermission($user, Price::class, 'duplicate')
            && $this->canMutate($price);
    }
}
