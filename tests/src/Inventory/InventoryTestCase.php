<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Inventory;

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\Inventory\InventoryServiceProvider;

abstract class InventoryTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);
        $providers[] = InventoryServiceProvider::class;

        return $providers;
    }

    protected function defineFixtureMigrations(): void
    {
        parent::defineFixtureMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/inventory');
    }
}
