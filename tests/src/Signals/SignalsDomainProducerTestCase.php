<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Feedback\FeedbackServiceProvider;
use AIArmada\Products\ProductsServiceProvider;
use AIArmada\Promotions\PromotionsServiceProvider;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Sluggable\Actions\BuildSelfHealingRouteKeyAction;
use Spatie\Sluggable\Actions\ExtractIdentifierFromSelfHealingRouteKeyAction;
use Spatie\Sluggable\Actions\GenerateSlugAction;
use Spatie\Sluggable\SluggableServiceProvider;

abstract class SignalsDomainProducerTestCase extends SignalsTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        foreach (['products', 'promotions', 'feedback'] as $package) {
            $app['config']->set($package . '.owner.enabled', true);
            $app['config']->set($package . '.owner.include_global', false);
            $app['config']->set($package . '.owner.auto_assign_on_create', true);
            $app['config']->set('signals.integrations.' . $package . '.enabled', true);
        }

        $app['config']->set('media-library.media_model', Media::class);
        $app['config']->set('media-library.disk_name', 'public');
        $app['config']->set('activitylog.enabled', false);
        $app['config']->set('sluggable.actions', [
            'generate_slug' => GenerateSlugAction::class,
            'build_self_healing_route_key' => BuildSelfHealingRouteKeyAction::class,
            'extract_identifier_from_self_healing_route_key' => ExtractIdentifierFromSelfHealingRouteKeyAction::class,
        ]);
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), SluggableServiceProvider::class, ProductsServiceProvider::class, PromotionsServiceProvider::class, FeedbackServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        foreach (['products', 'promotions', 'feedback'] as $package) {
            $this->loadMigrationsFrom(__DIR__ . '/../../../packages/' . $package . '/database/migrations');
        }

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/product-media');
    }

    protected function setUp(): void
    {
        parent::setUp();

        app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    }
}
