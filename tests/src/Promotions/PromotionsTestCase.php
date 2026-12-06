<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Promotions;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class PromotionsTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'cashier-chip', 'checkout', 'chip', 'contacting', 'customers', 'docs', 'inventory', 'orders', 'pricing', 'products', 'promotions', 'shipping', 'tax', 'vouchers'];
}
