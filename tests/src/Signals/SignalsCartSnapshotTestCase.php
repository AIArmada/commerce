<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

abstract class SignalsCartSnapshotTestCase extends SignalsTestCase
{
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/cart/database/migrations');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cart.owner.enabled', true);
        $app['config']->set('cart.owner.include_global', false);
        $app['config']->set('cart.owner.auto_assign_on_create', true);
        $app['config']->set('cart.events', false);
        $app['config']->set('cart.money.default_currency', 'MYR');
        $app['config']->set('cart.snapshots.analytics.high_value_threshold_minor', 1000);
        $app['config']->set('signals.integrations.filament_cart.enabled', true);
    }
}
