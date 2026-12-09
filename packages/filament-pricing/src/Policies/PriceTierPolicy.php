<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PriceTierPolicy
{
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    private function canAccessTier(PriceTier $tier): bool
    {
        return $this->canAccess($tier);
    }

    public function viewAny(mixed $user): bool
    {
        return $this->allowed($user, 'price-tier.viewAny');
    }

    public function view(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.view')
            && $this->canAccessTier($tier);
    }

    public function create(mixed $user): bool
    {
        return $this->allowed($user, 'price-tier.create');
    }

    public function update(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.update')
            && $this->canMutate($tier);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->allowed($user, 'price-tier.update');
    }

    public function delete(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.delete')
            && $this->canMutate($tier);
    }

    public function duplicate(mixed $user, PriceTier $tier): bool
    {
        return $this->allowed($user, 'price-tier.update')
            && $this->canMutate($tier);
    }

    private function allowed(mixed $user, string $ability): bool
    {
        return FilamentPermission::hasAbilityFor($user, $ability);
    }
}
