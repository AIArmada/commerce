<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Cart;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class CartTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'inventory', 'pricing', 'products', 'promotions', 'shipping', 'signals', 'vouchers'];
}
