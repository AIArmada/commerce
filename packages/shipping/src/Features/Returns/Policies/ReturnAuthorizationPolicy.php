<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Returns\Policies;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

class ReturnAuthorizationPolicy
{
    use HandlesAuthorization;

    public function viewAny(Authenticatable $user): bool
    {
        return $this->hasPermission($user, 'shipping.returns.view');
    }

    public function view(Authenticatable $user, ReturnAuthorization $rma): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return $this->hasPermission($user, 'shipping.returns.view');
        }

        return OwnerUiScope::canAccessRecord($rma);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->hasPermission($user, 'shipping.returns.create')
            && (! OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled || OwnerUiScope::canCreate(ReturnAuthorization::class));
    }

    public function update(Authenticatable $user, ReturnAuthorization $rma): bool
    {
        if ($rma->isCompleted() || $rma->isCancelled()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.returns.update')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($rma);
        }

        return true;
    }

    public function delete(Authenticatable $user, ReturnAuthorization $rma): bool
    {
        if (! $rma->isPending()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.returns.delete')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($rma);
        }

        return true;
    }

    public function approve(Authenticatable $user, ReturnAuthorization $rma): bool
    {
        if (! $rma->isPending()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.returns.approve')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($rma);
        }

        return true;
    }

    public function reject(Authenticatable $user, ReturnAuthorization $rma): bool
    {
        if (! $rma->isPending()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.returns.reject')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($rma);
        }

        return true;
    }

    public function receive(Authenticatable $user, ReturnAuthorization $rma): bool
    {
        if (! $rma->isApproved()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.returns.receive')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($rma);
        }

        return true;
    }

    public function complete(Authenticatable $user, ReturnAuthorization $rma): bool
    {
        if (! $rma->isReceived()) {
            return false;
        }

        if (! $this->hasPermission($user, 'shipping.returns.complete')) {
            return false;
        }

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            return OwnerUiScope::canMutateRecord($rma);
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
