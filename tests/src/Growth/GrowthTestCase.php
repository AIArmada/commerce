<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Growth;

use AIArmada\Commerce\Tests\Support\FixtureConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class GrowthTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'cashier-chip', 'checkout', 'chip', 'contacting', 'customers', 'docs', 'growth', 'inventory', 'orders', 'pricing', 'products', 'promotions', 'shipping', 'signals', 'tax', 'vouchers'];
}
