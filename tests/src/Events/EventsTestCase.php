<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Events;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;
use AIArmada\Inventory\InventoryServiceProvider;

abstract class EventsTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'cashier-chip', 'checkout', 'chip', 'communications', 'contacting', 'customers', 'docs', 'engagement', 'events', 'inventory', 'moderation', 'orders', 'pricing', 'products', 'promotions', 'references', 'seating', 'shipping', 'tax', 'ticketing', 'vouchers'];

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), InventoryServiceProvider::class];
    }
}
