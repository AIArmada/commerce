<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Links\LinksServiceProvider;

abstract class SignalsLinksProducerTestCase extends SignalsTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('links.owner.enabled', true);
        $app['config']->set('links.owner.include_global', false);
        $app['config']->set('links.owner.auto_assign_on_create', true);
        $app['config']->set('signals.integrations.links.enabled', true);
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), LinksServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/links/database/migrations');
    }
}
