<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\AffiliateNetwork;

abstract class IntegrationDisabledTestCase extends AffiliateNetworkTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('affiliate-network.integrations.affiliates.enabled', false);
    }
}
