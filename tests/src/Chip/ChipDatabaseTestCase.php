<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Chip;

use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\LazyDefaultOwnerResolver;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\SupportServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;

abstract class ChipDatabaseTestCase extends ChipContainerTestCase
{
    use RefreshPostgresDatabase;

    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            LaravelSettingsServiceProvider::class,
            SupportServiceProvider::class,
            ChipServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');
        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->postgresConfiguration());
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('activitylog.default_auth_driver', null);
        $app['config']->set('activitylog.enabled', false);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/chip/database/migrations');

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/users');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();

        app()->instance(OwnerResolverInterface::class, new LazyDefaultOwnerResolver);
    }
}
