<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Products;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\LazyDefaultOwnerResolver;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\SupportServiceProvider as CommerceSupportServiceProvider;
use AIArmada\Products\ProductsServiceProvider;
use DateInterval;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Sluggable\Actions\BuildSelfHealingRouteKeyAction;
use Spatie\Sluggable\Actions\ExtractIdentifierFromSelfHealingRouteKeyAction;
use Spatie\Sluggable\Actions\GenerateSlugAction;
use Spatie\Sluggable\SluggableServiceProvider;

abstract class ProductsTestCase extends Orchestra
{
    use RefreshPostgresDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/products/database/migrations');

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/users');
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/product-media');
    }

    protected function setUp(): void
    {
        parent::setUp();

        app()->instance(OwnerResolverInterface::class, new LazyDefaultOwnerResolver);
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

        $app['config']->set('media-library.media_model', Media::class);
        $app['config']->set('media-library.disk_name', 'public');
        $app['config']->set('sluggable.actions', [
            'generate_slug' => GenerateSlugAction::class,
            'build_self_healing_route_key' => BuildSelfHealingRouteKeyAction::class,
            'extract_identifier_from_self_healing_route_key' => ExtractIdentifierFromSelfHealingRouteKeyAction::class,
        ]);

        $app['config']->set('products.owner.enabled', true);
        $app['config']->set('products.owner.include_global', false);
        $app['config']->set('products.owner.auto_assign_on_create', true);

        $app['config']->set('permission.models.permission', Permission::class);
        $app['config']->set('permission.models.role', Role::class);
        $app['config']->set('permission.table_names.roles', 'roles');
        $app['config']->set('permission.table_names.permissions', 'permissions');
        $app['config']->set('permission.table_names.model_has_permissions', 'model_has_permissions');
        $app['config']->set('permission.table_names.model_has_roles', 'model_has_roles');
        $app['config']->set('permission.table_names.role_has_permissions', 'role_has_permissions');
        $app['config']->set('permission.column_names.role_pivot_key', 'role_id');
        $app['config']->set('permission.column_names.permission_pivot_key', 'permission_id');
        $app['config']->set('permission.column_names.model_morph_key', 'model_id');
        $app['config']->set('permission.column_names.team_foreign_key', 'team_id');
        $app['config']->set('permission.teams', false);
        $app['config']->set('permission.register_permission_check_method', true);
        $app['config']->set('permission.cache.expiration_time', DateInterval::createFromDateString('24 hours'));
        $app['config']->set('permission.cache.key', 'spatie.permission.cache');
        $app['config']->set('permission.cache.store', 'default');
    }

    protected function getPackageProviders($app): array
    {
        return [
            SluggableServiceProvider::class,
            CommerceSupportServiceProvider::class,
            ProductsServiceProvider::class,
        ];
    }
}
