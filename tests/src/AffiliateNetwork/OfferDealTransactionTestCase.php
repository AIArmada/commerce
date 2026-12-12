<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\AffiliateNetwork;

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;

abstract class OfferDealTransactionTestCase extends AffiliateNetworkTestCase
{
    use FreshPostgresSchema;

    protected function connectionsToTransact(): array
    {
        return [];
    }
}
