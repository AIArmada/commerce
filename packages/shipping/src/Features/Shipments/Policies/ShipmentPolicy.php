<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Shipments\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

class ShipmentPolicy
{
    use HandlesAuthorization;

    public function viewAny(Authenticatable $user): bool
    {
        return $this->hasPermission($user, 'shipping.shipments.view');
    }

    public function view(Authenticatable $user, Shipment $shipment): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return $this->hasPermission($user, 'shipping.shipments.view');
        }

        return OwnerUiScope::canAccessRecord($shipment);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->hasPermission($user, 'shipping.shipments.create')
            && (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled || OwnerUiScope::canCreate(Shipment::class));
    }

    public function update(Authenticatable $user, Shipment $shipment): bool
    {
        if ($shipment->isTerminal()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.shipments.update')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($shipment);
        }

        return true;
    }

    public function delete(Authenticatable $user, Shipment $shipment): bool
    {
        if (! $shipment->isCancellable()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.shipments.delete')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($shipment);
        }

        return true;
    }

    public function ship(Authenticatable $user, Shipment $shipment): bool
    {
        if (! $shipment->isPending()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.shipments.ship')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($shipment);
        }

        return true;
    }

    public function cancel(Authenticatable $user, Shipment $shipment): bool
    {
        if (! $shipment->isCancellable()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.shipments.cancel')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($shipment);
        }

        return true;
    }

    public function printLabel(Authenticatable $user, Shipment $shipment): bool
    {
        if ($shipment->tracking_number === null) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.shipments.print-label')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($shipment);
        }

        return true;
    }

    public function syncTracking(Authenticatable $user, Shipment $shipment): bool
    {
        if ($shipment->tracking_number === null) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.shipments.sync-tracking')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($shipment);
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
