<?php

declare(strict_types=1);

namespace AIArmada\Customers\Policies;

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\CommerceSupport\Policies\EnforcesOwnerScope;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final class AddressPolicy
{
    use EnforcesOwnerScope;
    use HandlesAuthorization;

    public function __construct(
        private ?AddressAdminApi $addressAdminApi = null,
    ) {}

    private function hasPermission(mixed $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }

        try {
            if ($user instanceof Authorizable) {
                return $user->can($permission);
            }

            if (is_object($user) && method_exists($user, 'hasPermissionTo')) {
                return (bool) $user->hasPermissionTo($permission);
            }

            if (is_object($user) && method_exists($user, 'can')) {
                return (bool) $user->can($permission);
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private function addressModelClass(): string
    {
        return ($this->addressAdminApi ?? app(AddressAdminApi::class))->addressModelClass();
    }

    public function viewAny(mixed $user): bool
    {
        return $this->hasPermission($user, 'customers.addresses.view')
            && $this->ownerContextAllowsAccess($this->addressModelClass());
    }

    public function view(mixed $user, Model $address): bool
    {
        return $this->hasPermission($user, 'customers.addresses.view')
            && $this->isViewableInOwnerScope($address);
    }

    public function create(mixed $user): bool
    {
        return $this->hasPermission($user, 'customers.addresses.create')
            && $this->ownerContextAllowsAccess($this->addressModelClass());
    }

    public function update(mixed $user, Model $address): bool
    {
        return $this->hasPermission($user, 'customers.addresses.update')
            && $this->isMutableInOwnerScope($address);
    }

    public function delete(mixed $user, Model $address): bool
    {
        return $this->hasPermission($user, 'customers.addresses.delete')
            && $this->isMutableInOwnerScope($address);
    }
}
