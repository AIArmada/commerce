<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\VouchersEngine;

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;

class VoucherSchemaEngineTestCase extends Orchestra
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');

        $app['config']->set('database.connections.testing', PostgresTestDatabase::freshConfiguration());
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/vouchers/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/promotions/database/migrations');
    }
}
