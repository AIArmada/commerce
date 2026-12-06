<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Seating;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class SeatingTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'communications', 'contacting', 'customers', 'events', 'inventory', 'products', 'seating', 'ticketing'];
}
