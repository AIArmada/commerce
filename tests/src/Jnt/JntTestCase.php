<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Jnt;

use AIArmada\Commerce\Tests\TestCase;
use Illuminate\Support\Facades\Schema;

abstract class JntTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('jnt.webhooks.enabled', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        if (! Schema::hasTable('webhook_calls')) {
            (require __DIR__ . '/../../../packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();
        }

        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/jnt/database/migrations');
    }
}
