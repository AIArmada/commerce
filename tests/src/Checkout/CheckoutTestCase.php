<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Checkout;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class CheckoutTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'affiliates', 'cart', 'cashier-chip', 'checkout', 'chip', 'communications', 'contacting', 'customers', 'docs', 'engagement', 'events', 'inventory', 'jnt', 'orders', 'pricing', 'products', 'promotions', 'seating', 'shipping', 'tax', 'ticketing', 'vouchers'];
}
