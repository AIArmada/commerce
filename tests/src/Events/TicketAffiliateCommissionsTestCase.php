<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Events;

final class TicketAffiliateCommissionsTestCase extends EventsTestCase
{
    protected const array PACKAGES = [...parent::PACKAGES, 'affiliates'];
}
