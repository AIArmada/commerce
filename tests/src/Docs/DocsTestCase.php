<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Docs;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class DocsTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'communications', 'contacting', 'customers', 'docs', 'orders', 'pricing', 'products'];
}
