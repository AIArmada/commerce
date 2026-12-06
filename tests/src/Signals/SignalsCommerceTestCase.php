<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

abstract class SignalsCommerceTestCase extends SignalsTestCase
{
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/orders/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/checkout/database/migrations');
    }
}
