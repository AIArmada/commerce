<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Orders;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class OrdersTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'cashier-chip', 'checkout', 'chip', 'communications', 'contacting', 'customers', 'docs', 'engagement', 'events', 'inventory', 'orders', 'pricing', 'products', 'promotions', 'seating', 'shipping', 'tax', 'ticketing', 'vouchers'];
}
