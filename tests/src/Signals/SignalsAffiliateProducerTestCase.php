<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Commerce\Tests\Affiliates\AffiliatesTestCase;
use AIArmada\Signals\SignalsServiceProvider;

abstract class SignalsAffiliateProducerTestCase extends AffiliatesTestCase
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

        $app['config']->set('signals.owner.enabled', false);
        $app['config']->set('signals.owner.include_global', false);
        $app['config']->set('signals.integrations.affiliates.enabled', true);
        $app['config']->set('affiliates.events.dispatch_webhooks', false);
    }
}
