<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Vouchers;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class VouchersTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'affiliates', 'cart', 'contacting', 'customers', 'links', 'orders', 'pricing', 'products', 'promotions', 'signals', 'vouchers'];
}
