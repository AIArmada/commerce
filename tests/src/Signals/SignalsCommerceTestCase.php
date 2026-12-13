<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Orders\OrdersServiceProvider;

abstract class SignalsCommerceTestCase extends SignalsTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('orders.notifications.payment_confirmation.enabled', false);
        $app['config']->set('orders.integrations.inventory.enabled', false);
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), OrdersServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/orders/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/checkout/database/migrations');
    }
}
