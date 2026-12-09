<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\Price;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PricePolicy
{
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    private function canAccessPrice(Price $price): bool
    {
        return $this->canAccess($price);
    }

    public function viewAny(mixed $user): bool
    {
        return $this->allowed($user, 'price.viewAny');
    }

    public function view(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.view')
            && $this->canAccessPrice($price);
    }

    public function create(mixed $user): bool
    {
        return $this->allowed($user, 'price.create');
    }

    public function update(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.update')
            && $this->canMutate($price);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->allowed($user, 'price.update');
    }

    public function delete(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.delete')
            && $this->canMutate($price);
    }

    public function duplicate(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.update')
            && $this->canMutate($price);
    }

    private function allowed(mixed $user, string $ability): bool
    {
        return FilamentPermission::hasAbilityFor($user, $ability);
    }
}
