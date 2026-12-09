<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Growth;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;
use AIArmada\Commerce\Tests\Support\FixtureConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;

abstract class GrowthTestCase extends PackageDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app()->singleton(ConsentTokenResolver::class, FixtureConsentTokenResolver::class);
    }

    protected const array PACKAGES = ['addressing', 'cart', 'cashier-chip', 'checkout', 'chip', 'contacting', 'customers', 'docs', 'growth', 'inventory', 'orders', 'pricing', 'products', 'promotions', 'shipping', 'signals', 'tax', 'vouchers'];
}
