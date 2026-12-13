<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Engagement\EngagementServiceProvider;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;

abstract class SignalsEngagementTestCase extends SignalsTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('engagement.owner.enabled', true);
        $app['config']->set('engagement.owner.include_global', false);
        $app['config']->set('engagement.owner.auto_assign_on_create', true);
        $app['config']->set('signals.integrations.engagement.enabled', true);
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), EngagementServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/engagement/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    }
}
