<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Rewards;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class RewardsTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'affiliates', 'cart', 'contacting', 'customers', 'links', 'orders', 'pricing', 'products', 'rewards', 'signals', 'vouchers'];
}
