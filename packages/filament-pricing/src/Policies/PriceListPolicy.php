<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\PriceList;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PriceListPolicy
{
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    private function canAccessList(PriceList $priceList): bool
    {
        return $this->canAccess($priceList);
    }

    public function viewAny(mixed $user): bool
    {
        return $this->allowed($user, 'price-list.viewAny');
    }

    public function view(mixed $user, PriceList $priceList): bool
    {
        return $this->allowed($user, 'price-list.view')
            && $this->canAccessList($priceList);
    }

    public function create(mixed $user): bool
    {
        return $this->allowed($user, 'price-list.create');
    }

    public function update(mixed $user, PriceList $priceList): bool
    {
        return $this->allowed($user, 'price-list.update')
            && $this->canMutate($priceList);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->allowed($user, 'price-list.update');
    }

    public function delete(mixed $user, PriceList $priceList): bool
    {
        return $this->allowed($user, 'price-list.delete')
            && $this->canMutate($priceList);
    }

    public function duplicate(mixed $user, PriceList $priceList): bool
    {
        return $this->allowed($user, 'price-list.update')
            && $this->canMutate($priceList);
    }

    private function allowed(mixed $user, string $ability): bool
    {
        return FilamentPermission::hasAbilityFor($user, $ability);
    }
}
