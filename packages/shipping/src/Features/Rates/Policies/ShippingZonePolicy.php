<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Rates\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Shipping\Features\Rates\Models\ShippingZone;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

class ShippingZonePolicy
{
    use HandlesAuthorization;

    public function viewAny(Authenticatable $user): bool
    {
        return $this->hasPermission($user, 'shipping.zones.view');
    }

    public function view(Authenticatable $user, ShippingZone $zone): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return $this->hasPermission($user, 'shipping.zones.view');
        }

        return OwnerUiScope::canAccessRecord($zone);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->hasPermission($user, 'shipping.zones.create')
            && (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled || OwnerUiScope::canCreate(ShippingZone::class));
    }

    public function update(Authenticatable $user, ShippingZone $zone): bool
    {
        if (! $this->hasPermission($user, 'shipping.zones.update')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($zone);
        }

        return true;
    }

    public function delete(Authenticatable $user, ShippingZone $zone): bool
    {
        $hasRates = isset($zone->rates_count)
            ? $zone->rates_count > 0
            : $zone->rates()->exists();

        if ($hasRates) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.zones.delete')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($zone);
        }

        return true;
    }

    public function manageRates(Authenticatable $user, ShippingZone $zone): bool
    {
        if (! $this->hasPermission($user, 'shipping.zones.manage-rates')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($zone);
        }

        return true;
    }

    protected function hasPermission(Authenticatable $user, string $permission): bool
    {
        if (method_exists($user, 'hasPermissionTo')) {
            return $user->hasPermissionTo($permission);
        }

        if ($user instanceof Authorizable) {
            return $user->can($permission);
        }

        return false;
    }
}
