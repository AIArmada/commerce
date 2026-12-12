<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Affiliates;

use AIArmada\Affiliates\AffiliatesServiceProvider;
use AIArmada\Cart\CartServiceProvider;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\LazyDefaultOwnerResolver;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\SupportServiceProvider as CommerceSupportServiceProvider;
use AIArmada\Contacting\ContactingServiceProvider;
use AIArmada\Links\LinksServiceProvider;
use AIArmada\Orders\Features\Lifecycle\FeatureServiceProvider as OrdersLifecycleServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelPdf\PdfServiceProvider;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;

/**
 * Slim case for the affiliates-engine suite: six providers and four
 * migration paths instead of the monorepo-wide base case. Only four test
 * files reach outside the engine (cart storage/registry, order rows,
 * voucher DTOs), so only those migrations ride along. Media,
 * notifications, and permission tables are intentionally absent.
 */
abstract class AffiliatesTestCase extends Orchestra
{
    use RefreshPostgresDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/affiliates/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/contacting/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/links/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/cart/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/orders/database/migrations');

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/users');
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/products');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();

        app()->instance(OwnerResolverInterface::class, new LazyDefaultOwnerResolver);

        (new OrdersLifecycleServiceProvider($this->app))->register();
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->postgresConfiguration());

        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');

        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('cart.money.default_currency', 'USD');

        $app['config']->set('data.date_format', DATE_ATOM);
        $app['config']->set('data.date_timezone', null);
        $app['config']->set('data.max_transformation_depth', 512);
        $app['config']->set('data.throw_when_max_transformation_depth_reached', true);

        $app['config']->set('affiliates.owner.enabled', false);
        $app['config']->set('affiliates.owner.include_global', false);
        $app['config']->set('affiliates.registration.approval_mode', 'admin');
    }

    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            PdfServiceProvider::class,
            LaravelSettingsServiceProvider::class,
            CommerceSupportServiceProvider::class,
            ContactingServiceProvider::class,
            CartServiceProvider::class,
            LinksServiceProvider::class,
            AffiliatesServiceProvider::class,
        ];
    }
}
