<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\Price;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class PricePolicy
{
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    private function canAccessPrice(Price $price): bool
    {
        return $this->canAccess($price);
    }

    /**
     * Determine whether the user can view any prices.
     */
    public function viewAny(mixed $user): bool
    {
        return $this->allowed($user, 'price.viewAny');
    }

    /**
     * Determine whether the user can view the price.
     */
    public function view(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.view')
            && $this->canAccessPrice($price);
    }

    /**
     * Determine whether the user can create prices.
     */
    public function create(mixed $user): bool
    {
        return $this->allowed($user, 'price.create');
    }

    /**
     * Determine whether the user can update the price.
     */
    public function update(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.update')
            && $this->canMutate($price);
    }

    /**
     * Determine whether the user can update any prices.
     */
    public function updateAny(mixed $user): bool
    {
        return $this->allowed($user, 'price.update');
    }

    /**
     * Determine whether the user can delete the price.
     */
    public function delete(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.delete')
            && $this->canMutate($price);
    }

    /**
     * Determine whether the user can duplicate the price.
     */
    public function duplicate(mixed $user, Price $price): bool
    {
        return $this->allowed($user, 'price.update')
            && $this->canMutate($price);
    }

    private function allowed(mixed $user, string $ability): bool
    {
        return FilamentPermission::hasAbility($ability)
            || ($user instanceof Authorizable && $user->can($ability));
    }
}
