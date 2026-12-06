<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Customers;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class CustomersTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'contacting', 'customers', 'orders', 'products'];
}
