<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Engagement;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;

abstract class EngagementTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'communications', 'contacting', 'customers', 'engagement', 'events', 'inventory', 'products', 'seating', 'ticketing'];
}
