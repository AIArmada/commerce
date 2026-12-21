<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\PriceList;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PriceListPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'viewAny');
    }

    public function view(mixed $user, PriceList $priceList): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'view')
            && $this->canAccess($priceList);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'create');
    }

    public function update(mixed $user, PriceList $priceList): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'update')
            && $this->canMutate($priceList);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'updateAny');
    }

    public function delete(mixed $user, PriceList $priceList): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'delete')
            && $this->canMutate($priceList);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'delete');
    }

    public function duplicate(mixed $user, PriceList $priceList): bool
    {
        return $this->hasModelPermission($user, PriceList::class, 'duplicate')
            && $this->canMutate($priceList);
    }
}
