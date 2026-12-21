<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Policies;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Billing\CustomerOwnerResolver;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Database\Eloquent\Model;

final class BillableCustomerPolicy
{
    use AuthorizesModelPermissions;
    use HandlesAuthorization;

    public function viewAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Cashier::$customerModel, 'viewAny')
            && $this->ownerContextAllows();
    }

    public function view(mixed $user, Model $customer): bool
    {
        return $this->hasModelPermission($user, $customer::class, 'view')
            && $this->canAccessCustomer($customer);
    }

    public function create(mixed $user): bool
    {
        return $this->hasModelPermission($user, Cashier::$customerModel, 'create')
            && $this->ownerContextAllows();
    }

    public function update(mixed $user, Model $customer): bool
    {
        return $this->hasModelPermission($user, $customer::class, 'update')
            && $this->canAccessCustomer($customer);
    }

    public function updateAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Cashier::$customerModel, 'update')
            && $this->ownerContextAllows();
    }

    public function delete(mixed $user, Model $customer): bool
    {
        return $this->hasModelPermission($user, $customer::class, 'delete')
            && $this->canAccessCustomer($customer);
    }

    public function deleteAny(mixed $user): bool
    {
        return $this->hasModelPermission($user, Cashier::$customerModel, 'delete')
            && $this->ownerContextAllows();
    }

    private function ownerContextAllows(): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
            return true;
        }

        return OwnerContext::resolve() !== null || OwnerContext::isExplicitGlobal();
    }

    private function canAccessCustomer(Model $customer): bool
    {
        if (! $this->ownerContextAllows()) {
            return false;
        }

        if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
            return true;
        }

        return app(CustomerOwnerResolver::class)->canAccess($customer, OwnerContext::resolve());
    }
}
