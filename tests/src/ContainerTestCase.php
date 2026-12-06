<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests;

use Orchestra\Testbench\TestCase as Orchestra;

abstract class ContainerTestCase extends Orchestra
{
    public function ignorePackageDiscoveriesFrom(): array
    {
        return ['*'];
    }

    protected function getPackageProviders($app): array
    {
        return [];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'unavailable');
        $app['config']->set('database.connections', []);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
    }
}
