<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Tax;

use AIArmada\Commerce\Tests\ContainerTestCase;
use AIArmada\Tax\TaxServiceProvider;

abstract class TaxContainerTestCase extends ContainerTestCase
{
    protected function getPackageProviders($app): array
    {
        return [TaxServiceProvider::class];
    }
}
