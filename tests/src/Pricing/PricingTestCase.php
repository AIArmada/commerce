<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Pricing;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class PricingTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'contacting', 'customers', 'pricing', 'products', 'promotions'];
}
