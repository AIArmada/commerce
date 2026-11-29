<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\VouchersEngine;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;

class VoucherSchemaEngineTestCase extends Orchestra
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');

        $driver = getenv('COMMERCE_ENGINE_DRIVER');

        if (! is_string($driver) || $driver === '') {
            $app['config']->set('database.connections.testing', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ]);

            return;
        }

        $app['config']->set('database.connections.testing', [
            'driver' => $driver,
            'host' => getenv('COMMERCE_ENGINE_HOST') ?: '127.0.0.1',
            'port' => getenv('COMMERCE_ENGINE_PORT') ?: null,
            'unix_socket' => getenv('COMMERCE_ENGINE_SOCKET') ?: '',
            'database' => getenv('COMMERCE_ENGINE_DATABASE'),
            'username' => getenv('COMMERCE_ENGINE_USERNAME') ?: null,
            'password' => getenv('COMMERCE_ENGINE_PASSWORD') ?: '',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'collation' => $driver === 'pgsql' ? null : 'utf8mb4_unicode_ci',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/vouchers/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/promotions/database/migrations');
    }
}
