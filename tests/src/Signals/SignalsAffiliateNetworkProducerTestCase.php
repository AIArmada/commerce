<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Commerce\Tests\AffiliateNetwork\AffiliateNetworkTestCase;
use AIArmada\Signals\SignalsServiceProvider;

abstract class SignalsAffiliateNetworkProducerTestCase extends AffiliateNetworkTestCase
{
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/signals/database/migrations');
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), SignalsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('signals.owner.enabled', true);
        $app['config']->set('signals.owner.include_global', false);
        $app['config']->set('signals.owner.auto_assign_on_create', true);
        $app['config']->set('signals.integrations.affiliate_network.enabled', true);
        $app['config']->set('affiliate-network.owner.enabled', true);
        $app['config']->set('affiliates.owner.enabled', true);
    }
}
