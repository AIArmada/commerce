<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Shipping;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class ShippingTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'contacting', 'customers', 'docs', 'inventory', 'jnt', 'orders', 'pricing', 'products', 'shipping'];
}
