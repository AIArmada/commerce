<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Communications;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class CommunicationsTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'communications', 'contacting', 'customers', 'engagement', 'events', 'inventory', 'products', 'seating', 'ticketing'];
}
