<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class PriceTierPolicy
{
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    private function canAccessTier(PriceTier $tier): bool
    {
        return $this->canAccess($tier);
    }

    /**
     * Determine whether the user can view any price tiers.
     */
    public function viewAny(mixed $user): bool
    {
        return $this->allowed($user, 'price-tier.viewAny');
    }

    /**
     * Determine whether the user can view the price tier.
     */
    public function view(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.view')
            && $this->canAccessTier($tier);
    }

    /**
     * Determine whether the user can create price tiers.
     */
    public function create(mixed $user): bool
    {
        return $this->allowed($user, 'price-tier.create');
    }

    /**
     * Determine whether the user can update the price tier.
     */
    public function update(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.update')
            && $this->canMutate($tier);
    }

    /**
     * Determine whether the user can update any price tiers.
     */
    public function updateAny(mixed $user): bool
    {
        return $this->allowed($user, 'price-tier.update');
    }

    /**
     * Determine whether the user can delete the price tier.
     */
    public function delete(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.delete')
            && $this->canMutate($tier);
    }

    /**
     * Determine whether the user can duplicate the price tier.
     */
    public function duplicate(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.update')
            && $this->canMutate($tier);
    }

    private function allowed(mixed $user, string $ability): bool
    {
        return FilamentPermission::hasAbility($ability)
            || ($user instanceof Authorizable && $user->can($ability));
    }
}
