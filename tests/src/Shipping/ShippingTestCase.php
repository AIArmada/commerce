<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Shipping;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;
use AIArmada\Inventory\InventoryServiceProvider;

abstract class ShippingTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'contacting', 'customers', 'docs', 'inventory', 'jnt', 'orders', 'pricing', 'products', 'shipping'];

    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);
        $providers[] = InventoryServiceProvider::class;

        return $providers;
    }
}
