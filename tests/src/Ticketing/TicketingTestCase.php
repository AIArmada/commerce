<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Ticketing;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;
use AIArmada\Inventory\InventoryServiceProvider;

abstract class TicketingTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'cashier-chip', 'checkout', 'chip', 'communications', 'contacting', 'customers', 'docs', 'engagement', 'events', 'inventory', 'orders', 'pricing', 'products', 'seating', 'shipping', 'ticketing'];

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), InventoryServiceProvider::class];
    }
}
