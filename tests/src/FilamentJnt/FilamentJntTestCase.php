<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentJnt;

use AIArmada\Commerce\Tests\FilamentTestCase;

abstract class FilamentJntTestCase extends FilamentTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('jnt.webhooks.enabled', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/jnt/database/migrations');
    }
}
