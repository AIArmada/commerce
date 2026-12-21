<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies;

use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\FilamentPricing\Policies\Concerns\HandlesPricingOwnerScoping;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Auth\Access\HandlesAuthorization;

final class PriceTierPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;
    use HandlesPricingOwnerScoping;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'viewAny');
    }

    public function view(mixed $user, PriceTier $tier): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'view')
            && $this->canAccess($tier);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'create');
    }

    public function update(mixed $user, PriceTier $tier): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'update')
            && $this->canMutate($tier);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'updateAny');
    }

    public function delete(mixed $user, PriceTier $tier): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'delete')
            && $this->canMutate($tier);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'delete');
    }

    public function duplicate(mixed $user, PriceTier $tier): bool
    {
        return $this->hasModelPermission($user, PriceTier::class, 'duplicate')
            && $this->canMutate($tier);
    }
}
