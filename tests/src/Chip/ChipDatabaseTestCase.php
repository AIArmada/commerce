<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Chip;

use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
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
    }

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();

        $owner = User::query()->create([
            'name' => 'Default Owner',
            'email' => 'default-owner@example.com',
            'password' => 'secret',
        ]);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    }

    protected function setUpDatabase(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }
}
