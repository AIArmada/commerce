<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity\Queries;

use AIArmada\Customers\Data\CustomerData;
use AIArmada\Customers\Models\Customer;

final readonly class CustomerDataMapper
{
    public function fromCustomer(Customer $customer): CustomerData
    {
        return new CustomerData(
            id: $customer->id,
            first_name: $customer->first_name,
            last_name: $customer->last_name,
            company: $customer->company,
            status: $customer->status->value,
            accepts_marketing: $customer->accepts_marketing,
        );
    }
}
