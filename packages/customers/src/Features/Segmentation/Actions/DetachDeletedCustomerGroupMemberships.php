<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Customers\Features\Segmentation\Models\CustomerGroup;
use AIArmada\Customers\Models\Customer;

final readonly class DetachDeletedCustomerGroupMemberships
{
    public function forCustomer(Customer $customer): void
    {
        if (Customer::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Customer::class, $customer->getKey());
        }

        $customer->getConnection()->table('customer_group_members')
            ->where('customer_id', $customer->getKey())
            ->delete();
    }

    public function forGroup(CustomerGroup $group): void
    {
        if (CustomerGroup::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(CustomerGroup::class, $group->getKey());
        }

        $group->getConnection()->table('customer_group_members')
            ->where('group_id', $group->getKey())
            ->delete();
    }
}
